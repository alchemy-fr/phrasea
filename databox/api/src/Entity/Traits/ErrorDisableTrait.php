<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use App\Audit\AuditIgnore;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

trait ErrorDisableTrait
{
    /**
     * @var list<array<string, mixed>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[AuditIgnore]
    private ?array $lastErrors = null;

    /**
     * @return list<array<string, mixed>>
     */
    public function getLastErrors(): array
    {
        return $this->lastErrors ?? [];
    }

    /**
     * @param array<string, mixed> $error
     */
    public function appendError(array $error): void
    {
        $this->lastErrors[] = $error;
    }

    /**
     * @param list<array<string, mixed>> $lastErrors
     */
    public function setLastErrors(array $lastErrors): void
    {
        $this->lastErrors = $lastErrors;
    }

    public function getErrorCount(): int
    {
        return count($this->lastErrors ?? []);
    }

    public function clearErrors(): void
    {
        $this->lastErrors = null;
    }
}
