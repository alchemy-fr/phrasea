<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Model\Output\Audit\AssetAuditOutput;
use App\Entity\Core\Asset;
use App\Repository\Core\AssetRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Audit\AssetAccessExplainer;
use App\Service\Asset\Audit\AssetDistributionResolver;
use App\Service\Log\AuditLogRetention;

/**
 * Where an asset is distributed and who may see it, for the users managing its permissions. A trashed or
 * quarantined asset is audited too.
 *
 * @implements ProviderInterface<AssetAuditOutput>
 */
final class AssetAuditProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly AssetDistributionResolver $distributionResolver,
        private readonly AssetAccessExplainer $accessExplainer,
        private readonly AuditLogRetention $auditLogRetention,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AssetAuditOutput
    {
        $asset = $this->assetRepository->find((string) $uriVariables['id']);
        if (!$asset instanceof Asset) {
            return null;
        }
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT_PERMISSIONS, $asset);

        $output = new AssetAuditOutput();
        $this->distributionResolver->resolve($asset, $output);
        $output->access = $this->accessExplainer->explain($asset);
        $output->retentionDays = $this->auditLogRetention->getDays();

        return $output;
    }
}
