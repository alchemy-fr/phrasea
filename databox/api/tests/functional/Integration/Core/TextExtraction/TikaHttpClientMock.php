<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Core\TextExtraction;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * The Tika server of the test environment: answers the text set by the test, and records the requests.
 */
final class TikaHttpClientMock implements HttpClientInterface
{
    private string $content = '';

    /**
     * @var array<array{url: string, headers: array<string, string>}>
     */
    private array $requests = [];

    private MockHttpClient $client;

    public function __construct()
    {
        $this->client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = [];
            foreach ($options['normalized_headers'] as $name => $values) {
                $headers[$name] = substr($values[0], strlen($name) + 2);
            }
            $this->requests[] = [
                'url' => $url,
                'headers' => $headers,
            ];

            return new JsonMockResponse([['X-TIKA:content' => $this->content]]);
        }, 'http://tika:9998');
    }

    public function setContent(string $content): void
    {
        $this->content = $content;
    }

    /**
     * @return array<array{url: string, headers: array<string, string>}>
     */
    public function getRequests(): array
    {
        return $this->requests;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return $this;
    }
}
