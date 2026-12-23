<?php

declare(strict_types=1);

namespace App\Consumer;

/**
 * A commit its target could not be notified of for now: the worker sends it again.
 */
final class TargetDeliveryException extends \RuntimeException
{
    /**
     * @param int|null $statusCode the status of the response, null when the target did not answer
     */
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
