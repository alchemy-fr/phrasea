<?php

declare(strict_types=1);

namespace App\Tests\Unit\Consumer;

use App\Consumer\TargetDeliveryReporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

class TargetDeliveryReporterTest extends TestCase
{
    #[DataProvider('getStatusCodes')]
    public function testAnAnswerIsRetryableOrNot(int $statusCode, bool $retryable): void
    {
        $client = new MockHttpClient(new MockResponse('', [
            'http_code' => $statusCode,
            'response_headers' => $statusCode >= 300 && $statusCode < 400 ? ['Location' => 'https://elsewhere.example.com/'] : [],
        ]));

        try {
            $client->request('POST', 'https://example.com/enqueue', ['max_redirects' => 0])->getContent();
            $this->fail(sprintf('A %d answer must throw', $statusCode));
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($statusCode, $e->getResponse()->getStatusCode());
            $this->assertSame($retryable, TargetDeliveryReporter::isRetryable($e));
        }
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function getStatusCodes(): array
    {
        return [
            'redirection' => [302, false],
            'permanent redirection' => [308, false],
            'bad request' => [400, false],
            'unauthorized' => [401, false],
            'forbidden' => [403, false],
            'not found' => [404, false],
            'gone' => [410, false],
            'unprocessable' => [422, false],
            'request timeout' => [408, true],
            'too early' => [425, true],
            'too many requests' => [429, true],
            'server error' => [500, true],
            'bad gateway' => [502, true],
            'unavailable' => [503, true],
            'gateway timeout' => [504, true],
        ];
    }

    public function testNoAnswerIsRetryable(): void
    {
        $this->assertTrue(TargetDeliveryReporter::isRetryable(new TransportException('Could not resolve host')));
        $this->assertTrue(TargetDeliveryReporter::isRetryable(new TimeoutException('Idle timeout reached')));
        // The refusal to reach the private network
        $this->assertTrue(TargetDeliveryReporter::isRetryable(new TransportException('Host "10.0.0.1" is blocked for "http://10.0.0.1/enqueue".')));
    }

    public function testTheStatusIsDescribedWithoutTheAnswer(): void
    {
        $this->assertSame('HTTP 403 Forbidden', TargetDeliveryReporter::describeStatus(403));
        $this->assertSame('HTTP 503 Service Unavailable', TargetDeliveryReporter::describeStatus(503));
        $this->assertSame('HTTP 499', TargetDeliveryReporter::describeStatus(499));
    }
}
