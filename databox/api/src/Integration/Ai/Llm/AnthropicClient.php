<?php

declare(strict_types=1);

namespace App\Integration\Ai\Llm;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Messages\Message;
use Anthropic\Messages\TextBlock;
use App\Notification\UserNotifyableException;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Messages API of Anthropic, through the official SDK.
 */
final readonly class AnthropicClient implements LlmClientInterface
{
    private const int MAX_RETRIES = 2;

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    public function complete(LlmRequest $request, LlmSettings $settings): array
    {
        $client = new Client(
            apiKey: $settings->apiKey ?? '',
            requestOptions: [
                'timeout' => (float) $settings->timeout,
                'maxRetries' => self::MAX_RETRIES,
                'transporter' => new Psr18Client($this->httpClient),
            ],
            openTelemetry: false,
        );

        try {
            $message = $client->messages->create(...self::buildParameters($request, $settings));
        } catch (AuthenticationException|PermissionDeniedException $e) {
            throw new UserNotifyableException(null, 'AI integration: credentials refused', sprintf('Anthropic refused the API key (HTTP %d): %s', $e->status ?? 0, $e->getAPIMessage() ?? $e->getMessage()), 0, $e);
        } catch (AnthropicException $e) {
            throw new LlmException(sprintf('Anthropic request failed: %s', $e->getMessage()), 0, $e);
        }

        return self::parseMessage($message);
    }

    /**
     * Named arguments of MessagesService::create().
     *
     * @return array<string, mixed>
     */
    public static function buildParameters(LlmRequest $request, LlmSettings $settings): array
    {
        $content = [];
        foreach ($request->images as $image) {
            if ($image->hasLabel()) {
                $content[] = ['type' => 'text', 'text' => (string) $image->label];
            }
            $content[] = [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'mediaType' => $image->type,
                    'data' => base64_encode($image->data),
                ],
            ];
        }
        $content[] = ['type' => 'text', 'text' => $request->userText];

        return [
            'model' => $settings->model,
            'maxTokens' => $request->maxTokens,
            'system' => $request->systemPrompt,
            'messages' => [
                ['role' => 'user', 'content' => $content],
            ],
            'outputConfig' => [
                'format' => [
                    'type' => 'json_schema',
                    'schema' => $request->schema,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function parseMessage(Message $message): array
    {
        if ('refusal' === $message->stopReason) {
            $explanation = $message->stopDetails?->explanation;

            throw new LlmRefusalException(sprintf('The model refused to answer%s', null !== $explanation && '' !== $explanation ? ': '.$explanation : ''));
        }
        if ('max_tokens' === $message->stopReason) {
            throw new LlmException('The answer was cut by the maximum number of tokens: raise "maxTokens"');
        }

        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                return OpenAiCompatibleClient::decodeObject($block->text);
            }
        }

        throw new LlmException('The model answered no text');
    }
}
