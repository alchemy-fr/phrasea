<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Core\TextExtraction;

use Alchemy\CoreBundle\Listener\ClientExceptionListener;
use App\Integration\Core\TextExtraction\TikaClient;
use App\Integration\Core\TextExtraction\TikaOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

class TikaClientTest extends TestCase
{
    private string $path;

    /**
     * @var array{method: string, url: string, headers: array<string, string>, body: string}|null
     */
    private ?array $request = null;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'tika');
        file_put_contents($this->path, 'document-bytes');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testTheFileIsSentRawWithTheOcrHeaders(): void
    {
        $client = $this->createClient(new JsonMockResponse([['X-TIKA:content' => 'Hello']]));

        $result = $client->extract($this->path, 'application/pdf', new TikaOptions(
            languages: ['eng', 'fra'],
            pdfOcrStrategy: TikaOptions::PDF_OCR_ONLY,
            maxLength: 1000,
            ocrTimeout: 42,
        ));

        $this->assertNotNull($result);
        $this->assertSame('PUT', $this->request['method']);
        $this->assertSame('http://tika:9998/rmeta/text', $this->request['url']);
        $this->assertSame('document-bytes', $this->request['body']);
        $headers = $this->request['headers'];
        $this->assertSame('application/pdf', $headers['content-type']);
        $this->assertSame('application/json', $headers['accept']);
        $this->assertSame('eng+fra', $headers['x-tika-ocrlanguage']);
        $this->assertSame('ocr_only', $headers['x-tika-pdfocrstrategy']);
        $this->assertSame('42', $headers['x-tika-ocrtimeoutseconds']);
        $this->assertSame('1000', $headers['writelimit']);
        $this->assertSame('0', $headers['maxembeddedresources']);
        $this->assertArrayNotHasKey('x-tika-ocrskipocr', $headers);
    }

    public function testDisabledOcrSkipsItEvenInThePdfPages(): void
    {
        $client = $this->createClient(new JsonMockResponse([['X-TIKA:content' => 'Hello']]));

        $client->extract($this->path, null, new TikaOptions(ocr: false, pdfOcrStrategy: TikaOptions::PDF_OCR_ONLY));

        $headers = $this->request['headers'];
        $this->assertSame('true', $headers['x-tika-ocrskipocr']);
        $this->assertSame('no_ocr', $headers['x-tika-pdfocrstrategy']);
        $this->assertSame('application/octet-stream', $headers['content-type']);
    }

    public function testTheTextIsTheOneOfTheDocumentItself(): void
    {
        $client = $this->createClient(new JsonMockResponse([
            ['X-TIKA:content' => "Page one\nPage two", 'Content-Type' => 'application/pdf'],
            ['X-TIKA:content' => 'Attachment', 'X-TIKA:embedded_resource_path' => '/attachment.txt'],
        ]));

        $result = $client->extract($this->path, 'application/pdf', new TikaOptions());

        $this->assertSame("Page one\nPage two", $result->text);
        $this->assertFalse($result->truncated);
    }

    public function testTheTruncationIsReported(): void
    {
        $client = $this->createClient(new JsonMockResponse([
            ['X-TIKA:content' => 'Hel', 'X-TIKA:Exception:write_limit_reached' => 'true'],
        ]));

        $result = $client->extract($this->path, 'application/pdf', new TikaOptions());

        $this->assertSame('Hel', $result->text);
        $this->assertTrue($result->truncated);
    }

    public function testADocumentWithoutContentGivesAnEmptyText(): void
    {
        $client = $this->createClient(new JsonMockResponse([['Content-Type' => 'image/png']]));

        $result = $client->extract($this->path, 'image/png', new TikaOptions());

        $this->assertSame('', $result->text);
    }

    public function testAFileTikaCannotParseGivesNoResult(): void
    {
        $client = $this->createClient(new JsonMockResponse([
            ['X-TIKA:EXCEPTION:container_exception' => "org.apache.tika.exception.EncryptedDocumentException\n\tat ..."],
        ]));

        $this->assertNull($client->extract($this->path, 'application/pdf', new TikaOptions()));
    }

    public function testUnprocessableAndUnsupportedFilesGiveNoResult(): void
    {
        foreach ([415, 422] as $status) {
            $client = $this->createClient(new MockResponse('', ['http_code' => $status]));

            $this->assertNull($client->extract($this->path, 'application/pdf', new TikaOptions()), (string) $status);
        }
    }

    public function testAnUnavailableServerFails(): void
    {
        $client = $this->createClient(new MockResponse('', ['http_code' => 503]));

        $this->expectException(HttpExceptionInterface::class);
        $client->extract($this->path, 'application/pdf', new TikaOptions());
    }

    private function createClient(MockResponse $response): TikaClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $headers = [];
            foreach ($options['normalized_headers'] as $name => $values) {
                $headers[$name] = substr($values[0], strlen($name) + 2);
            }
            $this->request = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => self::readBody($options['body']),
            ];

            return $response;
        }, 'http://tika:9998');

        return new TikaClient($http, new ClientExceptionListener(), new NullLogger());
    }

    private static function readBody(mixed $body): string
    {
        if (is_string($body)) {
            return $body;
        }
        if (is_resource($body)) {
            return (string) stream_get_contents($body, -1, 0);
        }

        $content = '';
        while ('' !== $chunk = $body(16384)) {
            $content .= $chunk;
        }

        return $content;
    }
}
