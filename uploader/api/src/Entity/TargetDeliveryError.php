<?php

declare(strict_types=1);

namespace App\Entity;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A commit its target could not be notified of (see TargetDeliveryReporter).
 *
 * Never holds the authorization key of the target, nor the request sent to it.
 */
#[ORM\Table(name: 'target_delivery_error')]
#[ORM\Index(columns: ['target_id', 'created_at'], name: 'target_delivery_error_target_idx')]
#[ORM\Index(columns: ['created_at'], name: 'target_delivery_error_created_at_idx')]
#[ORM\Entity]
class TargetDeliveryError extends AbstractUuidEntity implements \Stringable
{
    final public const int MESSAGE_MAX_LENGTH = 1000;
    final public const int RESPONSE_BODY_MAX_LENGTH = 2000;

    #[ORM\ManyToOne(targetEntity: Target::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Target $target;

    /**
     * Null once the commit is deleted, as the acknowledged ones are.
     */
    #[ORM\ManyToOne(targetEntity: Commit::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Commit $commit;

    /**
     * The status of the response, null when the target did not answer.
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $statusCode;

    #[ORM\Column(type: Types::STRING, length: self::MESSAGE_MAX_LENGTH)]
    private string $message;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $responseBody;

    /**
     * Whether the worker sends the commit again by itself.
     */
    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $retryable;

    /**
     * 1 for the first delivery of the message, then one more per retry of the worker.
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $attempt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Target $target,
        ?Commit $commit,
        ?int $statusCode,
        string $message,
        ?string $responseBody,
        bool $retryable,
        int $attempt,
    ) {
        parent::__construct();
        $this->target = $target;
        $this->commit = $commit;
        $this->statusCode = $statusCode;
        $this->message = self::truncate($message, self::MESSAGE_MAX_LENGTH);
        $this->responseBody = null !== $responseBody && '' !== $responseBody
            ? self::truncate($responseBody, self::RESPONSE_BODY_MAX_LENGTH)
            : null;
        $this->retryable = $retryable;
        $this->attempt = $attempt;
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * The text as valid UTF-8, which is what the database accepts, cut to its first characters.
     */
    private static function truncate(string $text, int $maxLength): string
    {
        // PostgreSQL refuses the NUL character in a text
        $text = str_replace("\0", '', mb_scrub($text, 'UTF-8'));

        return mb_strlen($text) > $maxLength ? mb_substr($text, 0, $maxLength - 1).'…' : $text;
    }

    public function getTarget(): Target
    {
        return $this->target;
    }

    public function getCommit(): ?Commit
    {
        return $this->commit;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function getAttempt(): int
    {
        return $this->attempt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __toString(): string
    {
        return $this->message;
    }
}
