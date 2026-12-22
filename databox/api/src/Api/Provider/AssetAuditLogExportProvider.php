<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Core\Asset;
use App\Repository\Core\AssetRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\Audit\AssetDistributionResolver;
use App\Service\Log\AuditLogCsvExporter;
use App\Service\Log\AuditLogFinder;
use App\Service\Log\AuditLogRedactor;
use App\Util\ContentDispositionUtil;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The entries AssetAuditLogCollectionProvider lists, as a CSV file.
 *
 * @implements ProviderInterface<Response>
 */
final class AssetAuditLogExportProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly AssetDistributionResolver $distributionResolver,
        private readonly AssetNameResolver $assetNameResolver,
        private readonly AuditLogFinder $auditLogFinder,
        private readonly AuditLogRedactor $auditLogRedactor,
        private readonly AuditLogCsvExporter $csvExporter,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Response
    {
        $asset = $this->assetRepository->find((string) $uriVariables['id']);
        if (!$asset instanceof Asset) {
            return null;
        }
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT_PERMISSIONS, $asset);

        $queryBuilder = $this->auditLogFinder->createAssetQueryBuilder(
            $operation,
            $asset,
            $this->distributionResolver->getReadableShares($asset),
        );
        // Every right is checked here: a refusal or an error can no longer be answered once the response is sent
        $visibility = $this->auditLogRedactor->resolveAssetVisibility(
            $asset,
            $this->auditLogFinder->iterateData($queryBuilder, AuditLogRedactor::getCollectionActions()),
        );
        $filename = sprintf('%s-history.csv', $this->assetNameResolver->resolveNameAsString($asset) ?: $asset->getId());

        return new StreamedResponse(function () use ($queryBuilder, $visibility): void {
            $output = fopen('php://output', 'w');
            $this->csvExporter->export($output, $this->auditLogFinder->iterate($queryBuilder), $visibility);
            fclose($output);
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => ContentDispositionUtil::make(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
        ]);
    }
}
