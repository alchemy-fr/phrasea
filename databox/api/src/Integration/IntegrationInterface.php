<?php

declare(strict_types=1);

namespace App\Integration;

use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Contracts\Translation\TranslatableInterface;

interface IntegrationInterface
{
    public static function getName(): string;

    public static function requiresWorkspace(): bool;

    public static function getDisplayName(): string;

    /**
     * A short sentence describing what the integration does, shown in the catalog.
     */
    public static function getDescription(): TranslatableInterface;

    /**
     * The catalog categories, the first one being the main one.
     *
     * @return IntegrationCategory[]
     */
    public static function getCategories(): array;

    public function buildConfiguration(NodeBuilder $builder): void;

    /**
     * @param array<string, mixed> $userConfig
     *
     * @return array<string, mixed>
     */
    public function generateConfigurationDefaults(array $userConfig): array;

    /**
     * Prepares the (normalized) configuration of an integration copy, e.g. to renew its secrets.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function prepareDuplicateConfiguration(array $config): array;

    public function validateConfiguration(IntegrationConfig $config): void;

    /**
     * Normalizes the configuration to be persisted to database.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function normalizeConfiguration(array $config, ?Workspace $workspace): array;

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function denormalizeConfiguration(array $config, ?Workspace $workspace): array;

    /**
     * Shown to the editors of the integration. Like resolveClientConfiguration(), it never
     * holds a resolved reference (instance variables, secrets): a configuration value comes
     * from IntegrationConfig::getClientValue().
     *
     * @return list<array{label: string, description: string, value: string}>
     */
    public function getConfigurationInfo(IntegrationConfig $config): array;

    /**
     * @return array<string, mixed> The exposed configuration through API, to every user of the integration
     */
    public function resolveClientConfiguration(WorkspaceIntegration $workspaceIntegration, IntegrationConfig $config): array;

    /**
     * This is used to filter integrations from client.
     *
     * @return list<IntegrationContext>
     */
    public function getSupportedContexts(): array;
}
