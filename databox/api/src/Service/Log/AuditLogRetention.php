<?php

declare(strict_types=1);

namespace App\Service\Log;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * How long the audit log entries are kept (AUDIT_LOG_RETENTION_DAYS).
 */
final readonly class AuditLogRetention
{
    private const int DEFAULT_DAYS = 365;

    public function __construct(
        #[Autowire('%env(AUDIT_LOG_RETENTION_DAYS)%')]
        private string $days,
    ) {
    }

    /**
     * @return int 0 when the entries are kept forever
     */
    public function getDays(): int
    {
        // An invalid value makes the purge fail: nothing is deleted
        return '' === $this->days ? self::DEFAULT_DAYS : max(0, (int) $this->days);
    }
}
