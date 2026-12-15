<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Upload;

use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pushes a local file to another Phrasea application through its multipart
 * upload API (storage-bundle "/uploads").
 *
 * The target API decides the part size and presigns the first parts when the
 * upload is created; the parts are then PUT straight to the storage. Expired
 * or missing URLs are asked to "/uploads/{id}/parts", transient failures are
 * retried and the upload is cancelled if a part cannot be sent. The target
 * API limits the upload requests of a user: a call it refuses for now (429
 * with a Retry-After delay) is sent again after the delay.
 *
 * The returned payload is what the target API expects as "multipart" when
 * creating the resource (asset, rendition...).
 */
final readonly class MultipartUploader
{
    private const int MAX_ATTEMPTS = 3;

    private const int MAX_RATE_LIMIT_RETRIES = 5;

    /**
     * Seconds, at most, waited before sending again a call refused by the rate limit.
     */
    private const int MAX_RETRY_AFTER = 60;

    /**
     * @param HttpClientInterface $storageClient client used for the presigned PUTs (no API credentials)
     */
    public function __construct(
        private HttpClientInterface $storageClient,
    ) {
    }

    /**
     * @param HttpClientInterface $apiClient client authenticated against the target API (base URI set)
     *
     * @return array{uploadId: string, parts: list<array{PartNumber: int, ETag: string}>}
     */
    public function upload(HttpClientInterface $apiClient, string $filePath, string $filename, ?string $type): array
    {
        $size = filesize($filePath);
        if (false === $size) {
            throw new \InvalidArgumentException(sprintf('Cannot read size of file "%s"', $filePath));
        }

        $upload = $this->requestApi($apiClient, 'POST', '/uploads', [
            'json' => [
                'filename' => $filename,
                'type' => $type,
                'size' => $size,
            ],
        ]);

        $uploadId = $upload['id'];
        $chunkSize = (int) $upload['chunkSize'];
        if ($chunkSize < 1) {
            throw new \UnexpectedValueException(sprintf('Invalid part size %d returned for upload "%s"', $chunkSize, $uploadId));
        }
        /** @var array<int, string> $urls JSON keys "1", "2"... become integer keys */
        $urls = $upload['urls'] ?? [];
        // Absent from the response of an API predating it: the parts are then sent without any Content-Type
        $partContentType = $upload['partContentType'] ?? null;
        // An empty file still needs one (empty) part
        $partCount = max(1, (int) ceil($size / $chunkSize));

        $handle = fopen($filePath, 'r');
        if (false === $handle) {
            throw new \InvalidArgumentException(sprintf('Cannot open file "%s"', $filePath));
        }

        try {
            $parts = [];
            for ($partNumber = 1; $partNumber <= $partCount; ++$partNumber) {
                $offset = ($partNumber - 1) * $chunkSize;
                $parts[] = [
                    'PartNumber' => $partNumber,
                    'ETag' => $this->putPart(
                        $apiClient,
                        $uploadId,
                        $urls,
                        $partContentType,
                        $partNumber,
                        $handle,
                        $offset,
                        min($chunkSize, $size - $offset),
                    ),
                ];
            }
        } catch (\Throwable $e) {
            $this->cancel($apiClient, $uploadId);

            throw $e;
        } finally {
            fclose($handle);
        }

        return [
            'uploadId' => $uploadId,
            'parts' => $parts,
        ];
    }

    /**
     * @param array<int, string> $urls            presigned URLs, renewed in place when needed
     * @param string|null        $partContentType Content-Type of the multipart upload, which every part must send
     * @param resource           $handle
     */
    private function putPart(
        HttpClientInterface $apiClient,
        string $uploadId,
        array &$urls,
        ?string $partContentType,
        int $partNumber,
        $handle,
        int $offset,
        int $length,
    ): string {
        $refreshed = false;
        if (!isset($urls[$partNumber])) {
            $urls = $this->fetchUrls($apiClient, $uploadId, $partNumber) + $urls;
            $refreshed = true;
        }

        $headers = ['Content-Length' => $length];
        if (null !== $partContentType) {
            $headers['Content-Type'] = $partContentType;
        }

        $attempt = 0;
        while (true) {
            ++$attempt;
            fseek($handle, $offset);
            try {
                $responseHeaders = $this->storageClient->request('PUT', $urls[$partNumber] ?? throw new \UnexpectedValueException(sprintf('No upload URL for part %d', $partNumber)), [
                    'headers' => $headers,
                    'body' => self::createBodyReader($handle, $length),
                ])->getHeaders();

                return $responseHeaders['etag'][0] ?? throw new \UnexpectedValueException(sprintf('Missing ETag in the response of part %d', $partNumber));
            } catch (HttpExceptionInterface $e) {
                $status = $e->getResponse()->getStatusCode();
                if (403 === $status && !$refreshed) {
                    // The presigned URL expired during a long transfer: renew the remaining ones
                    $urls = $this->fetchUrls($apiClient, $uploadId, $partNumber) + $urls;
                    $refreshed = true;
                    --$attempt;

                    continue;
                }
                if ($status < 500 || $attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }
            } catch (TransportExceptionInterface $e) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param resource $handle
     */
    private static function createBodyReader($handle, int $length): \Closure
    {
        $read = 0;

        return static function (int $size) use ($handle, $length, &$read): string {
            $toRead = min($size, $length - $read);
            if ($toRead <= 0) {
                return '';
            }
            $data = fread($handle, $toRead);
            if (false === $data) {
                throw new \RuntimeException('Cannot read the file to upload');
            }
            $read += strlen($data);

            return $data;
        };
    }

    /**
     * @return array<int, string> part number => presigned URL, from $from (as many as the API signs at once)
     */
    private function fetchUrls(HttpClientInterface $apiClient, string $uploadId, int $from): array
    {
        return $this->requestApi($apiClient, 'POST', '/uploads/'.$uploadId.'/parts', [
            'json' => ['from' => $from],
        ])['urls'];
    }

    private function requestApi(HttpClientInterface $apiClient, string $method, string $path, array $options): array
    {
        for ($attempt = 1;; ++$attempt) {
            $response = $apiClient->request($method, $path, $options);
            if (429 === $response->getStatusCode() && $attempt <= self::MAX_RATE_LIMIT_RETRIES) {
                // Without a delay, the refusal is not temporary (e.g. too many uploads in progress)
                $retryAfter = trim($response->getHeaders(false)['retry-after'][0] ?? '');
                if (ctype_digit($retryAfter)) {
                    sleep(min((int) $retryAfter, self::MAX_RETRY_AFTER));

                    continue;
                }
            }

            return $response->toArray();
        }
    }

    private function cancel(HttpClientInterface $apiClient, string $uploadId): void
    {
        try {
            // Reading the status sends the request now and surfaces its errors here
            $apiClient->request('DELETE', '/uploads/'.$uploadId)->getStatusCode();
        } catch (\Throwable) {
            // The pending upload is pruned by the target anyway; keep the original error
        }
    }
}
