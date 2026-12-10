<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Ai\Llm;

use App\Integration\Ai\Llm\LlmException;
use App\Integration\Ai\Llm\LlmImage;
use App\Integration\Ai\Llm\LlmProvider;
use App\Integration\Ai\Llm\LlmRefusalException;
use App\Integration\Ai\Llm\LlmRequest;
use App\Integration\Ai\Llm\LlmSettings;
use App\Integration\Ai\Llm\OpenAiCompatibleClient;
use App\Integration\IntegrationPrivateOrigins;
use App\Notification\UserNotifyableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class OpenAiCompatibleClientTest extends TestCase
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

    /**
     * @return iterable<string, array{string, string|null, string, string}>
     */
    public static function provideProviders(): iterable
    {
        yield 'openai' => [LlmProvider::OPENAI, null, 'https://api.openai.com/v1/chat/completions', 'max_completion_tokens'];
        yield 'ollama' => [LlmProvider::OLLAMA, null, 'http://ollama:11434/v1/chat/completions', 'max_tokens'];
        yield 'mistral' => [LlmProvider::MISTRAL, null, 'https://api.mistral.ai/v1/chat/completions', 'max_tokens'];
        yield 'gemini' => [LlmProvider::GEMINI, null, 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'max_tokens'];
        yield 'openrouter' => [LlmProvider::OPENROUTER, null, 'https://openrouter.ai/api/v1/chat/completions', 'max_tokens'];
        yield 'compatible' => [LlmProvider::OPENAI_COMPATIBLE, 'https://llm.example.com/v1/', 'https://llm.example.com/v1/chat/completions', 'max_tokens'];
    }

    #[DataProvider('provideProviders')]
    public function testTheRequestOfEachProvider(string $provider, ?string $baseUrl, string $expectedUrl, string $maxTokensKey): void
    {
        $client = $this->createClient(self::answer('{"description": "A cat"}'));

        $result = $client->complete($this->createRequest(), new LlmSettings($provider, 'vision-model', LlmProvider::getBaseUrl($provider, $baseUrl), 'secret-key', 60));

        $this->assertSame(['description' => 'A cat'], $result);
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame($expectedUrl, $request['url']);
        $this->assertContains('Authorization: Bearer secret-key', $request['options']['headers']);

        $body = json_decode($request['options']['body'], true);
        $this->assertSame('vision-model', $body['model']);
        $this->assertSame(1000, $body[$maxTokensKey]);
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertSame(['role' => 'system', 'content' => 'System prompt'], $body['messages'][0]);
        $this->assertSame('user', $body['messages'][1]['role']);
        $this->assertSame([
            [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:image/png;base64,'.base64_encode('PNG DATA')],
            ],
            ['type' => 'text', 'text' => 'Describe it'],
        ], $body['messages'][1]['content']);
        $this->assertSame([
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'test_schema',
                'strict' => true,
                'schema' => self::SCHEMA,
            ],
        ], $body['response_format']);
    }

    public function testWithoutKeyNorImage(): void
    {
        $client = $this->createClient(self::answer('{"description": null}'));

        $result = $client->complete(
            new LlmRequest('System prompt', 'Describe it', self::SCHEMA, 1000),
            new LlmSettings(LlmProvider::OLLAMA, 'llava', LlmProvider::getBaseUrl(LlmProvider::OLLAMA, null)),
        );

        $this->assertSame(['description' => null], $result);
        foreach ($this->requests[0]['options']['headers'] as $header) {
            $this->assertStringStartsNotWith('Authorization', $header);
        }
        $body = json_decode($this->requests[0]['options']['body'], true);
        $this->assertCount(1, $body['messages'][1]['content']);
    }

    public function testTheImagesAreSentInOrderWithTheirLabels(): void
    {
        $request = new LlmRequest('System prompt', 'Check it', self::SCHEMA, 1000, [
            new LlmImage('LOGO', 'image/png', 'Reference image 1: Official logo'),
            new LlmImage('ASSET', 'image/jpeg', 'Asset to check'),
            new LlmImage('OTHER', 'image/webp', ' '),
        ]);

        $body = OpenAiCompatibleClient::buildBody($request, $this->createSettings());

        $this->assertSame([
            ['type' => 'text', 'text' => 'Reference image 1: Official logo'],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,'.base64_encode('LOGO')]],
            ['type' => 'text', 'text' => 'Asset to check'],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode('ASSET')]],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/webp;base64,'.base64_encode('OTHER')]],
            ['type' => 'text', 'text' => 'Check it'],
        ], $body['messages'][1]['content']);
        $this->assertSame(LlmRequest::DEFAULT_SCHEMA_NAME, $body['response_format']['json_schema']['name']);
    }

    public function testAJsonWrappedInACodeBlockIsRead(): void
    {
        $client = $this->createClient(self::answer("```json\n{\"description\": \"A dog\"}\n```"));

        $this->assertSame(['description' => 'A dog'], $client->complete($this->createRequest(), $this->createSettings()));
    }

    public function testARefusal(): void
    {
        $client = $this->createClient(new JsonMockResponse([
            'choices' => [['message' => ['role' => 'assistant', 'content' => null, 'refusal' => 'I cannot help'], 'finish_reason' => 'stop']],
        ]));

        $this->expectException(LlmRefusalException::class);
        $client->complete($this->createRequest(), $this->createSettings());
    }

    public function testACutAnswer(): void
    {
        $client = $this->createClient(new JsonMockResponse([
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{"descr'], 'finish_reason' => 'length']],
        ]));

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('maxTokens');
        $client->complete($this->createRequest(), $this->createSettings());
    }

    public function testInvalidJson(): void
    {
        $client = $this->createClient(self::answer('A cat on a sofa'));

        $this->expectException(LlmException::class);
        $client->complete($this->createRequest(), $this->createSettings());
    }

    #[DataProvider('provideRefusedCredentials')]
    public function testRefusedCredentialsAreNotified(int $status): void
    {
        $client = $this->createClient(new MockResponse('{"error": {"message": "Incorrect API key"}}', ['http_code' => $status]));

        try {
            $client->complete($this->createRequest(), $this->createSettings());
            $this->fail('Expected an exception');
        } catch (UserNotifyableException $e) {
            $this->assertStringContainsString('Incorrect API key', $e->getMessage());
            $this->assertStringNotContainsString('secret-key', $e->getMessage());
        }
    }

    /**
     * @return iterable<int, array{int}>
     */
    public static function provideRefusedCredentials(): iterable
    {
        yield [401];
        yield [403];
    }

    #[DataProvider('provideTransientErrors')]
    public function testOtherErrorsFailWithoutNotification(int $status): void
    {
        $client = $this->createClient(new MockResponse('{"error": "busy"}', ['http_code' => $status]));

        try {
            $client->complete($this->createRequest(), $this->createSettings());
            $this->fail('Expected an exception');
        } catch (LlmException $e) {
            $this->assertStringContainsString((string) $status, $e->getMessage());
        }
    }

    /**
     * @return iterable<int, array{int}>
     */
    public static function provideTransientErrors(): iterable
    {
        yield [429];
        yield [500];
        yield [503];
    }

    public function testATransportErrorFailsWithoutNotification(): void
    {
        $client = $this->createClient(new MockResponse('', ['error' => 'Connection refused']));

        $this->expectException(LlmException::class);
        $client->complete($this->createRequest(), $this->createSettings());
    }

    public function testAnUnlistedPrivateServerCannotBeReached(): void
    {
        $client = $this->createClient(self::answer('{}'));

        try {
            $client->complete($this->createRequest(), new LlmSettings(LlmProvider::OPENAI_COMPATIBLE, 'model', 'http://169.254.169.254/v1'));
            $this->fail('The request to the private network must be refused');
        } catch (LlmException) {
        }
        $this->assertSame([], $this->requests);
    }

    private static function answer(string $content): JsonMockResponse
    {
        return new JsonMockResponse([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
        ]);
    }

    private function createRequest(): LlmRequest
    {
        return new LlmRequest('System prompt', 'Describe it', self::SCHEMA, 1000, [new LlmImage('PNG DATA', 'image/png')], 'test_schema');
    }

    private function createSettings(): LlmSettings
    {
        return new LlmSettings(LlmProvider::OPENAI, 'gpt-test', LlmProvider::getBaseUrl(LlmProvider::OPENAI, null), 'secret-key');
    }

    private function createClient(MockResponse $response): OpenAiCompatibleClient
    {
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return $response;
        });

        // The public providers of the tests are listed: no DNS resolution in the tests
        return new OpenAiCompatibleClient($mock, new IntegrationPrivateOrigins(null, null, implode(',', [
            'https://api.openai.com',
            'http://ollama:11434',
            'https://api.mistral.ai',
            'https://generativelanguage.googleapis.com',
            'https://openrouter.ai',
            'https://llm.example.com',
        ])));
    }
}
