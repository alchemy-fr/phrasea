<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

use Alchemy\CoreBundle\Listener\ClientExceptionListener;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HTTP client of the Apache Tika server (official `apache/tika:*-full` image, Tesseract included).
 *
 * The file is sent raw to `PUT /rmeta/text`: unlike `/tika`, it honors the `writeLimit` header
 * and flags the truncation in the metadata of the document.
 */
class TikaClient
{
    private const string CONTENT_KEY = 'X-TIKA:content';
    private const string WRITE_LIMIT_REACHED_KEY = 'X-TIKA:Exception:write_limit_reached';
    private const string CONTAINER_EXCEPTION_KEY = 'X-TIKA:EXCEPTION:container_exception';

    public function __construct(
        private readonly HttpClientInterface $tikaClient,
        private readonly ClientExceptionListener $clientExceptionListener,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return TikaResult|null null when Tika cannot read the file (unsupported, encrypted, corrupted)
     */
    public function extract(string $path, ?string $mimeType, TikaOptions $options): ?TikaResult
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => $mimeType ?: 'application/octet-stream',
            'Content-Length' => (string) filesize($path),
            // A fresh connection per document: curl cannot resend a stream body on a kept-alive
            // connection closed by the server in the meantime.
            'Connection' => 'close',
            'writeLimit' => (string) $options->maxLength,
            // The attachments of the document are not extracted
            'maxEmbeddedResources' => '0',
            'X-Tika-OCRLanguage' => implode('+', $options->languages),
            'X-Tika-OCRtimeoutSeconds' => (string) $options->ocrTimeout,
            'X-Tika-PDFOcrStrategy' => $options->ocr ? $options->pdfOcrStrategy : TikaOptions::PDF_OCR_NONE,
        ];
        if (!$options->ocr) {
            $headers['X-Tika-OCRskipOcr'] = 'true';
        }

        $body = fopen($path, 'r');
        if (false === $body) {
            throw new \RuntimeException(sprintf('Unable to read "%s"', $path));
        }

        try {
            return $this->clientExceptionListener->wrapClientRequest(function () use ($headers, $body, $options, $path): ?TikaResult {
                $response = $this->tikaClient->request('PUT', '/rmeta/text', [
                    'headers' => $headers,
                    'body' => $body,
                    // Tika answers once the whole document is parsed
                    'timeout' => $options->duration,
                    'max_duration' => $options->duration,
                ]);

                $status = $response->getStatusCode();
                if (415 === $status || 422 === $status) {
                    $this->logger->info(sprintf('Tika cannot extract the text of "%s" (HTTP %d)', basename($path), $status));

                    return null;
                }

                return $this->parseResponse($response->toArray(), $path);
            });
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }
    }

    /**
     * @param list<mixed> $documents
     */
    private function parseResponse(array $documents, string $path): ?TikaResult
    {
        // The first document is the file itself, the next ones its embedded resources
        $document = $documents[0] ?? null;
        if (!is_array($document)) {
            return null;
        }

        $text = self::getStringValue($document, self::CONTENT_KEY) ?? '';
        $exception = self::getStringValue($document, self::CONTAINER_EXCEPTION_KEY);
        if (null !== $exception) {
            $this->logger->info(sprintf('Tika failed to parse "%s": %s', basename($path), strtok($exception, "\n")));
            if ('' === trim($text)) {
                return null;
            }
        }

        return new TikaResult(
            $text,
            in_array(strtolower(self::getStringValue($document, self::WRITE_LIMIT_REACHED_KEY) ?? ''), ['true', '1'], true),
        );
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function getStringValue(array $document, string $key): ?string
    {
        $value = $document[$key] ?? null;
        if (is_array($value)) {
            $value = implode("\n", array_filter($value, is_scalar(...)));
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
