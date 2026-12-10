<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Ai\Llm;

use App\Integration\Ai\Llm\AnthropicClient;
use App\Integration\Ai\Llm\LlmException;
use App\Integration\Ai\Llm\LlmImage;
use App\Integration\Ai\Llm\LlmProvider;
use App\Integration\Ai\Llm\LlmRefusalException;
use App\Integration\Ai\Llm\LlmRequest;
use App\Integration\Ai\Llm\LlmSettings;
use App\Notification\UserNotifyableException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class AnthropicClientTest extends TestCase
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => ['description' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]]],
        'required' => ['description'],
        'additionalProperties' => false,
    ];

    /**
     * @var list<array{method: string, url: string, options: array<string, mixed>}>
     */
    private array $requests = [];

    public function testTheParametersOfTheMessage(): void
    {
        $parameters = AnthropicClient::buildParameters($this->createRequest(), $this->createSettings());

        $this->assertSame([
            'model' => 'claude-opus-5-5',
            'maxTokens' => 1000,
            'system' => 'System prompt',
            'messages' => [[
                'role' => 'user',
                'content' => [
                    [
                        'type' => 'image',
                        'source' => [
                            'type' => 'base64',
                            'mediaType' => 'image/png',
                            'data' => base64_encode('PNG DATA'),
                        ],
                    ],
                    ['type' => 'text', 'text' => 'Describe it'],
                ],
            ]],
            'outputConfig' => [
                'format' => [
                    'type' => 'json_schema',
                    'schema' => self::SCHEMA,
                ],
            ],
        ], $parameters);
    }

    public function testTheImagesAreSentInOrderWithTheirLabels(): void
    {
        $request = new LlmRequest('System prompt', 'Check it', self::SCHEMA, 1000, [
            new LlmImage('LOGO', 'image/png', 'Reference image 1: Official logo'),
            new LlmImage('ASSET', 'image/jpeg', 'Asset to check'),
        ]);

        $parameters = AnthropicClient::buildParameters($request, $this->createSettings());

        $this->assertSame([
            ['type' => 'text', 'text' => 'Reference image 1: Official logo'],
            ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => base64_encode('LOGO')]],
            ['type' => 'text', 'text' => 'Asset to check'],
            ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode('ASSET')]],
            ['type' => 'text', 'text' => 'Check it'],
        ], $parameters['messages'][0]['content']);
    }

    public function testWithoutImage(): void
    {
        $parameters = AnthropicClient::buildParameters(new LlmRequest('System prompt', 'Describe it', self::SCHEMA, 1000), $this->createSettings());

        $this->assertSame([['type' => 'text', 'text' => 'Describe it']], $parameters['messages'][0]['content']);
    }

    public function testTheRequestSentAndTheAnswerRead(): void
    {
        $client = $this->createClient(self::message([['type' => 'text', 'text' => '{"description": "A cat"}']]));

        $this->assertSame(['description' => 'A cat'], $client->complete($this->createRequest(), $this->createSettings()));

        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.anthropic.com/v1/messages', $request['url']);
        $this->assertContains('authorization: Bearer secret-key', self::lowerHeaders($request['options']['headers']));

        $body = json_decode($request['options']['body'], true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame(1000, $body['max_tokens']);
        $this->assertSame('System prompt', $body['system']);
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertSame([
            'type' => 'image',
            'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode('PNG DATA')],
        ], $body['messages'][0]['content'][0]);
        $this->assertSame(['type' => 'text', 'text' => 'Describe it'], $body['messages'][0]['content'][1]);
        $this->assertSame(['format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]], $body['output_config']);
    }

    public function testTheTextFollowingTheThinkingIsRead(): void
    {
        $client = $this->createClient(self::message([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => '{"description": null}'],
        ]));

        $this->assertSame(['description' => null], $client->complete($this->createRequest(), $this->createSettings()));
    }

    public function testARefusal(): void
    {
        $client = $this->createClient(self::message([], 'refusal', ['type' => 'refusal', 'category' => null, 'explanation' => 'Declined']));

        $this->expectException(LlmRefusalException::class);
        $this->expectExceptionMessage('Declined');
        $client->complete($this->createRequest(), $this->createSettings());
    }

    public function testACutAnswer(): void
    {
        $client = $this->createClient(self::message([['type' => 'text', 'text' => '{"descr']], 'max_tokens'));

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('maxTokens');
        $client->complete($this->createRequest(), $this->createSettings());
    }

    public function testRefusedCredentialsAreNotified(): void
    {
        $client = $this->createClient(self::error(401, 'authentication_error', 'invalid x-api-key'));

        try {
            $client->complete($this->createRequest(), $this->createSettings());
            $this->fail('Expected an exception');
        } catch (UserNotifyableException $e) {
            $this->assertStringContainsString('invalid x-api-key', $e->getMessage());
            $this->assertStringNotContainsString('secret-key', $e->getMessage());
        }
    }

    public function testOtherErrorsFailWithoutNotification(): void
    {
        $client = $this->createClient(self::error(400, 'invalid_request_error', 'Bad schema'));

        try {
            $client->complete($this->createRequest(), $this->createSettings());
            $this->fail('Expected an exception');
        } catch (LlmException $e) {
            $this->assertStringContainsString('Bad schema', $e->getMessage());
        }
    }

    /**
     * @param list<array<string, mixed>> $content
     * @param array<string, mixed>|null  $stopDetails
     */
    private static function message(array $content, string $stopReason = 'end_turn', ?array $stopDetails = null): JsonMockResponse
    {
        return new JsonMockResponse([
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'stop_details' => $stopDetails,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]);
    }

    private static function error(int $status, string $type, string $message): JsonMockResponse
    {
        return new JsonMockResponse(['type' => 'error', 'error' => ['type' => $type, 'message' => $message]], ['http_code' => $status]);
    }

    /**
     * @param string[] $headers
     *
     * @return string[]
     */
    private static function lowerHeaders(array $headers): array
    {
        return array_map(static function (string $header): string {
            [$name, $value] = explode(':', $header, 2);

            return strtolower(trim($name)).': '.trim($value);
        }, $headers);
    }

    private function createRequest(): LlmRequest
    {
        return new LlmRequest('System prompt', 'Describe it', self::SCHEMA, 1000, [new LlmImage('PNG DATA', 'image/png')]);
    }

    private function createSettings(): LlmSettings
    {
        return new LlmSettings(LlmProvider::ANTHROPIC, 'claude-opus-5-5', null, 'secret-key', 30);
    }

    private function createClient(MockResponse $response): AnthropicClient
    {
        return new AnthropicClient(new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return $response;
        }));
    }
}
