<?php

declare(strict_types=1);

namespace App\Service\Log;

use App\Entity\Log\AuditLog;

final readonly class AuditLogCsvExporter
{
    private const array COLUMNS = [
        'date',
        'action',
        'actorType',
        'user',
        'userId',
        'impersonatorId',
        'objectType',
        'objectId',
        'objectLabel',
        'correlationId',
        'data',
    ];

    public function __construct(
        private AuditLogManager $auditLogManager,
        private AuditLogRedactor $auditLogRedactor,
    ) {
    }

    /**
     * @param resource           $stream
     * @param iterable<AuditLog> $logs
     */
    public function export($stream, iterable $logs, AuditLogVisibility $visibility): void
    {
        self::writeRow($stream, [...self::COLUMNS, ...($visibility->full ? ['ip'] : [])]);

        foreach ($logs as $log) {
            $data = $this->auditLogRedactor->redactData($log, $visibility);

            self::writeRow($stream, [
                $log->getDate()->format(\DateTimeInterface::ATOM),
                $log->getAction()->getKey(),
                $log->getActorType()->getKey(),
                $log->getUserName(),
                $log->getUserId(),
                $log->getImpersonatorId(),
                $this->auditLogManager->getObjectTypeKeyOf($log->getObjectType()),
                $log->getObjectId(),
                $log->getObjectLabel(),
                $log->getCorrelationId(),
                [] !== $data ? json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                ...($visibility->full ? [$log->getIp()] : []),
            ]);
        }
    }

    /**
     * @param resource           $stream
     * @param array<string|null> $cells
     */
    private static function writeRow($stream, array $cells): void
    {
        fputcsv($stream, array_map(self::escapeFormula(...), $cells), escape: '');
    }

    /**
     * Spreadsheets run a cell beginning with one of these characters as a formula, and the names and
     * labels come from the users.
     */
    private static function escapeFormula(?string $cell): string
    {
        $cell ??= '';

        return 1 === preg_match('/^[=+\-@\t\r]/', $cell) ? "'".$cell : $cell;
    }
}
