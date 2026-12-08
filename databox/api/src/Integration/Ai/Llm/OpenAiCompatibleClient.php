<?php

declare(strict_types=1);

namespace App\Integration\Ai\Llm;

use App\Integration\IntegrationPrivateOrigins;
use App\Notification\UserNotifyableException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Chat Completions API of OpenAI, also served by Ollama, Mistral, Gemini, OpenRouter, vLLM….
 */
final readonly class OpenAiCompatibleClient implements LlmClientInterface
{
    private const int ERROR_EXCERPT_LENGTH = 500;

    public function __construct(
        private HttpClientInterface $httpClient,
        private IntegrationPrivateOrigins $privateOrigins,
    ) {
    }

    public function complete(LlmRequest $request, LlmSettings $settings): array
    {
        $baseUrl = $settings->baseUrl ?? throw new LlmException(sprintf('No base URL for the provider "%s"', $settings->provider));

        $headers = [];
        if (null !== $settings->apiKey) {
            $headers['Authorization'] = 'Bearer '.$settings->apiKey;
        }

        // The base URL is set by a workspace editor: the private network is out of reach, but for
        // the origins of INTEGRATION_PRIVATE_ORIGINS
        $client = $this->privateOrigins->getClient($this->httpClient, $baseUrl);

        try {
            $response = $client->request('POST', $baseUrl.'/chat/completions', [
                'headers' => $headers,
                'json' => self::buildBody($request, $settings),
                'timeout' => $settings->timeout,
                'max_duration' => $settings->timeout,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new LlmException(sprintf('The provider "%s" could not be reached: %s', $settings->provider, $e->getMessage()), 0, $e);
        }

        if (401 === $status || 403 === $status) {
            throw new UserNotifyableException(null, 'AI integration: credentials refused', sprintf('The provider "%s" refused the API key (HTTP %d): %s', $settings->provider, $status, self::excerpt($content)));
        }
        if ($status >= 400) {
            throw new LlmException(sprintf('The provider "%s" answered HTTP %d: %s', $settings->provider, $status, self::excerpt($content)));
        }

        return self::parseResponse($content);
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildBody(LlmRequest $request, LlmSettings $settings): array
    {
        $userContent = [];
        foreach ($request->images as $image) {
            if ($image->hasLabel()) {
                $userContent[] = ['type' => 'text', 'text' => (string) $image->label];
            }
            $userContent[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => sprintf('data:%s;base64,%s', $image->type, base64_encode($image->data)),
                ],
            ];
        }
        $userContent[] = ['type' => 'text', 'text' => $request->userText];

        return [
            'model' => $settings->model,
            'messages' => [
                ['role' => 'system', 'content' => $request->systemPrompt],
                ['role' => 'user', 'content' => $userContent],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => $request->schemaName,
                    'strict' => true,
                    'schema' => $request->schema,
                ],
            ],
            // OpenAI refuses max_tokens on its reasoning models, the other servers only know max_tokens
            LlmProvider::OPENAI === $settings->provider ? 'max_completion_tokens' : 'max_tokens' => $request->maxTokens,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function parseResponse(string $content): array
    {
        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new LlmException(sprintf('Invalid JSON response: %s', $e->getMessage()), 0, $e);
        }

        $choice = is_array($data) ? ($data['choices'][0] ?? null) : null;
        if (!is_array($choice) || !is_array($choice['message'] ?? null)) {
            throw new LlmException(sprintf('Unexpected response: %s', self::excerpt($content)));
        }
        $message = $choice['message'];

        if (is_string($message['refusal'] ?? null) && '' !== $message['refusal']) {
            throw new LlmRefusalException(sprintf('The model refused to answer: %s', $message['refusal']));
        }
        if ('length' === ($choice['finish_reason'] ?? null)) {
            throw new LlmException('The answer was cut by the maximum number of tokens: raise "maxTokens"');
        }

        $text = $message['content'] ?? null;
        if (!is_string($text) || '' === trim($text)) {
            throw new LlmException('The model answered no content');
        }

        return self::decodeObject($text);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeObject(string $text): array
    {
        $text = trim($text);
        // Some models wrap the JSON in a Markdown code block despite the response format
        if (1 === preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $matches)) {
            $text = $matches[1];
        }

        try {
            $result = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new LlmException(sprintf('The model answered invalid JSON: %s', $e->getMessage()), 0, $e);
        }
        if (!is_array($result) || array_is_list($result) && [] !== $result) {
            throw new LlmException('The model did not answer a JSON object');
        }

        return $result;
    }

    private static function excerpt(string $content): string
    {
        $content = trim($content);

        return mb_strlen($content) > self::ERROR_EXCERPT_LENGTH ? mb_substr($content, 0, self::ERROR_EXCERPT_LENGTH).'…' : $content;
    }
}
