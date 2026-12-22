<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Core\Asset;
use App\Entity\Log\AuditLog;
use App\Repository\Core\AssetRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Audit\AssetDistributionResolver;
use App\Service\Log\AuditLogFinder;
use App\Service\Log\AuditLogRedactor;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The audit log entries of an asset and of the readable shares holding it, for the users managing its permissions.
 * AuditLogOutputMapper leaves out what only the admins may see.
 *
 * @implements ProviderInterface<AuditLog>
 */
final class AssetAuditLogCollectionProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly AssetDistributionResolver $distributionResolver,
        private readonly AuditLogFinder $auditLogFinder,
        private readonly AuditLogRedactor $auditLogRedactor,
    ) {
    }

    /**
     * @return Paginator<AuditLog>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Paginator
    {
        $asset = $this->assetRepository->find((string) $uriVariables['id']);
        if (!$asset instanceof Asset) {
            throw new NotFoundHttpException('Asset not found');
        }
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT_PERMISSIONS, $asset);

        $logs = $this->auditLogFinder->paginate($this->auditLogFinder->createAssetQueryBuilder(
            $operation,
            $asset,
            $this->distributionResolver->getReadableShares($asset),
        ), $operation);
        $this->auditLogRedactor->preloadCollections($logs);

        return $logs;
    }
}
