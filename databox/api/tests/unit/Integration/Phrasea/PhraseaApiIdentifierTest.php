<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Phrasea;

use App\Border\UploaderOrigins;
use App\Integration\IntegrationPrivateOrigins;
use App\Integration\Phrasea\PhraseaApiIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class PhraseaApiIdentifierTest extends TestCase
{
    private const string UPLOADER_API_URL = 'http://10.0.0.5:8080';
    private const string EXPOSE_API_URL = 'http://10.0.0.6:8080';

    public function testTheExpectedAppIsAccepted(): void
    {
        $requests = [];
        $this->createIdentifier(new JsonMockResponse(['app' => 'uploader', 'version' => '6.0.0', 'commit' => null]), $requests)
            ->assertIsUploaderApi(self::UPLOADER_API_URL);

        $this->assertSame(['GET '.self::UPLOADER_API_URL.'/_health/version'], array_column($requests, 0));
    }

    public function testTheTrailingSlashOfTheBaseUrlIsIgnored(): void
    {
        $requests = [];
        $this->createIdentifier(new JsonMockResponse(['app' => 'expose']), $requests)
            ->assertIsExposeApi(self::EXPOSE_API_URL.'/');

        $this->assertSame(['GET '.self::EXPOSE_API_URL.'/_health/version'], array_column($requests, 0));
    }

    public function testNoCredentialIsSentAndTheRequestIsBounded(): void
    {
        $requests = [];
        $this->createIdentifier(new JsonMockResponse(['app' => 'uploader']), $requests)
            ->assertIsUploaderApi(self::UPLOADER_API_URL);

        $options = $requests[0][1];
        $this->assertContains('Accept: application/json', $options['headers']);
        $this->assertEmpty(array_filter($options['headers'], static fn (string $header): bool => str_starts_with(strtolower($header), 'authorization')));
        $this->assertSame(5.0, (float) $options['timeout']);
        $this->assertSame(10.0, (float) $options['max_duration']);
        $this->assertSame(3, $options['max_redirects']);
    }

    public function testAnotherAppIsNamed(): void
    {
        try {
            $this->createIdentifier(new JsonMockResponse(['app' => 'databox']))
                ->assertIsUploaderApi(self::UPLOADER_API_URL);
            $this->fail('The Databox API is not the Uploader API');
        } catch (InvalidConfigurationException $e) {
            $this->assertSame('The URL answers as the Databox API, not the Uploader API: set the base URL of the Uploader API.', $e->getMessage());
            $this->assertSame('root.baseUrl', $e->getPath());
        }
    }

    public function testAnUnknownAppIsCitedTruncated(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The URL answers as the '.str_repeat('x', 50).' API, not the Expose API');

        $this->createIdentifier(new JsonMockResponse(['app' => str_repeat('x', 80)]))
            ->assertIsExposeApi(self::EXPOSE_API_URL);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function getUnidentifiedAnswers(): iterable
    {
        yield 'Phrasea API without app' => [new JsonMockResponse(['version' => '5.0.0', 'commit' => 'abc'])];
        yield 'app not a string' => [new JsonMockResponse(['app' => ['uploader']])];
        yield 'not found' => [new JsonMockResponse(['app' => 'uploader'], ['http_code' => 404])];
        yield 'unauthorized' => [new JsonMockResponse(['app' => 'uploader'], ['http_code' => 401])];
        yield 'redirection' => [new MockResponse('', ['http_code' => 302])];
        yield 'HTML page' => [new MockResponse('<html><body>{"app": "uploader"}</body></html>', ['response_headers' => ['Content-Type' => 'text/html']])];
        yield 'JSON scalar' => [new MockResponse('"uploader"')];
    }

    #[DataProvider('getUnidentifiedAnswers')]
    public function testAnUnidentifiedAnswerIsRefused(MockResponse $response): void
    {
        try {
            $this->createIdentifier($response)->assertIsUploaderApi(self::UPLOADER_API_URL);
            $this->fail('An answer that does not name the app is refused');
        } catch (InvalidConfigurationException $e) {
            $this->assertSame('The URL does not answer as a Phrasea Uploader API (GET /_health/version): set the base URL of the Uploader API.', $e->getMessage());
            $this->assertSame('root.baseUrl', $e->getPath());
        }
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function getUnreachableAnswers(): iterable
    {
        yield 'server error' => [new MockResponse('<html>Bad gateway</html>', ['http_code' => 502])];
        yield 'unavailable' => [new JsonMockResponse(['app' => 'databox'], ['http_code' => 503])];
        yield 'network error' => [new MockResponse('', ['error' => 'Could not resolve host'])];
    }

    #[DataProvider('getUnreachableAnswers')]
    public function testAnUnreachableApiIsNotChecked(MockResponse $response): void
    {
        $this->createIdentifier($response)->assertIsUploaderApi(self::UPLOADER_API_URL);

        $this->addToAssertionCount(1);
    }

    public function testATransportExceptionAtTheRequestIsNotChecked(): void
    {
        $identifier = new PhraseaApiIdentifier(
            new MockHttpClient(static fn () => throw new TransportException('Connection refused')),
            new UploaderOrigins(self::UPLOADER_API_URL, null),
            new IntegrationPrivateOrigins(self::EXPOSE_API_URL, null, null),
            new NullLogger(),
        );

        $identifier->assertIsUploaderApi(self::UPLOADER_API_URL);

        $this->addToAssertionCount(1);
    }

    public function testAnotherUploaderCannotReachThePrivateNetwork(): void
    {
        $requests = [];
        $this->createIdentifier(new JsonMockResponse(['app' => 'databox']), $requests)
            ->assertIsUploaderApi('http://169.254.169.254/latest');

        $this->assertSame([], $requests);
    }

    public function testAnExposeOutsideThePrivateOriginsCannotReachThePrivateNetwork(): void
    {
        $requests = [];
        $this->createIdentifier(new JsonMockResponse(['app' => 'databox']), $requests)
            ->assertIsExposeApi('http://10.0.0.7');

        $this->assertSame([], $requests);
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $requests
     */
    private function createIdentifier(MockResponse $response, array &$requests = []): PhraseaApiIdentifier
    {
        return new PhraseaApiIdentifier(
            new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $response): MockResponse {
                $requests[] = [$method.' '.$url, $options];

                return $response;
            }),
            new UploaderOrigins(self::UPLOADER_API_URL, null),
            new IntegrationPrivateOrigins(self::EXPOSE_API_URL, null, null),
            new NullLogger(),
        );
    }
}
