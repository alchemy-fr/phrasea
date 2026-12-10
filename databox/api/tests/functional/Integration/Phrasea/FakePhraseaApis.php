<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Phrasea;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * The HTTP client of PhraseaApiIdentifier in the test environment: GET /_health/version of
 * the base URLs set by the test is answered as declared, any other URL cannot be reached
 * (its application is then not checked). No request leaves the test.
 */
final class FakePhraseaApis implements HttpClientInterface
{
    /**
     * @var array<string, array{status: int, body: string}> by base URL, without trailing slash
     */
    private static array $answers = [];

    public static function answerAsApp(string $baseUrl, string $app): void
    {
        self::answer($baseUrl, 200, json_encode(['app' => $app, 'version' => 'dev', 'commit' => null], JSON_THROW_ON_ERROR));
    }

    public static function answer(string $baseUrl, int $status, string $body): void
    {
        self::$answers[rtrim($baseUrl, '/')] = ['status' => $status, 'body' => $body];
    }

    public static function reset(): void
    {
        self::$answers = [];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = new MockResponse('', ['error' => sprintf('Could not resolve host of "%s"', $url)]);
        foreach (self::$answers as $baseUrl => $answer) {
            if ('GET' === $method && $baseUrl.'/_health/version' === $url) {
                $response = new MockResponse($answer['body'], [
                    'http_code' => $answer['status'],
                    'response_headers' => ['Content-Type' => 'application/json'],
                ]);
            }
        }

        return new MockHttpClient($response)->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return new MockHttpClient()->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return clone $this;
    }
}
