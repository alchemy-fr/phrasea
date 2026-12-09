<?php

declare(strict_types=1);

namespace App\Service\Import\Profile;

use App\Entity\Core\AssetImport;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\AssetImport\AssetImportIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxIntegration;
use App\Integration\IntegrationManager;

/**
 * The import profile of the integration which created an import: an import created through
 * the API (POST /asset-imports) has none.
 */
final readonly class ImportProfileProvider
{
    public const array INTEGRATIONS = [
        AssetImportIntegration::NAME,
        RemoteInboxIntegration::NAME,
    ];

    public function __construct(
        private IntegrationManager $integrationManager,
    ) {
    }

    public function getProfile(AssetImport $import): ?ImportProfile
    {
        $integration = $import->getIntegration();
        if (!$integration instanceof WorkspaceIntegration || !in_array($integration->getIntegration(), self::INTEGRATIONS, true)) {
            return null;
        }

        return ImportProfile::fromConfig($this->integrationManager->getIntegrationConfiguration($integration));
    }

    public static function isRemoteInboxImport(AssetImport $import): bool
    {
        return RemoteInboxIntegration::NAME === $import->getIntegration()?->getIntegration();
    }
}
