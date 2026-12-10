<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use App\Entity\Core\Workspace;

interface ErrorDisableInterface
{
    public function getId(): string;

    /**
     * @return list<array<string, mixed>>
     */
    public function getLastErrors(): array;

    /**
     * @param array<string, mixed> $error
     */
    public function appendError(array $error): void;

    /**
     * @param list<array<string, mixed>> $lastErrors
     */
    public function setLastErrors(array $lastErrors): void;

    public function getErrorCount(): int;

    public function disableAfterErrors(): void;

    public function isEnabled(): bool;

    public function getWorkspace(): ?Workspace;

    public function getOwnerId(): ?string;
}
