<?php

declare(strict_types=1);

namespace App\Exception;

use ApiPlatform\Metadata\ErrorResource;
use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The similarity embedder is down or overloaded. It is its own error resource because API Platform
 * replaces the detail of the other 5xx errors by "Internal Server Error".
 */
#[ErrorResource(
    openapi: false,
    normalizationContext: [
        'skip_null_values' => true,
        'ignored_attributes' => ['trace', 'file', 'line', 'code', 'message', 'traceAsString', 'previous', 'headers', 'statusCode'],
    ],
)]
final class SimilarityEmbedderUnavailableException extends ServiceUnavailableHttpException implements ProblemExceptionInterface
{
    private const int RETRY_AFTER = 5;

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(self::RETRY_AFTER, 'The search in the images is temporarily unavailable, try again in a moment.', $previous);
    }

    public function getType(): string
    {
        return '/errors/similarity_embedder_unavailable';
    }

    public function getTitle(): string
    {
        return 'Image search unavailable';
    }

    public function getStatus(): int
    {
        return $this->getStatusCode();
    }

    public function getDetail(): string
    {
        return $this->getMessage();
    }

    public function getInstance(): ?string
    {
        return null;
    }
}
