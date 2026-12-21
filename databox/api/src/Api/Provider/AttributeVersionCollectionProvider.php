<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\ArrayPaginator;
use App\Attribute\Version\AttributeVersionAccess;
use App\Entity\Core\AttributeVersion;
use App\Security\Voter\AssetVoter;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The attribute versions of an asset, the last one first, for the editors of its attributes:
 * only the definitions they can see. Queried in SQL: a single asset, loaded by its ID, whose
 * rights are checked by the voter.
 */
final class AttributeVersionCollectionProvider extends AbstractAssetFilteredCollectionProvider
{
    private const int DEFAULT_LIMIT = 50;
    private const int MAX_LIMIT = 100;

    public function __construct(
        private readonly AttributeVersionAccess $access,
    ) {
    }

    protected function provideCollection(Operation $operation, array $uriVariables = [], array $context = []): array|object
    {
        $asset = $this->getAsset($operation);
        if (!$this->security->isGranted(AssetVoter::EDIT_ATTRIBUTES, $asset)) {
            throw new AccessDeniedHttpException('Cannot edit the attributes of the asset');
        }

        $limit = max(1, min(self::MAX_LIMIT, (int) self::getParameterValue($operation, 'limit', self::DEFAULT_LIMIT)));
        $page = max(1, (int) self::getParameterValue($operation, 'page', 1));

        $definitionIds = $this->access->getVisibleDefinitionIds($asset);
        $definitionId = self::getParameterValue($operation, 'definitionId');
        if (\is_string($definitionId) && '' !== $definitionId) {
            $definitionIds = array_values(array_intersect($definitionIds, [$definitionId]));
        }

        // Disabled history: the versions still waiting for their deletion are not shown
        if (empty($definitionIds) || !$asset->getWorkspace()->isAttributeHistoryEnabled()) {
            return new ArrayPaginator([], 0, $limit);
        }

        $queryBuilder = $this->em->createQueryBuilder()
            ->select('v')
            ->from(AttributeVersion::class, 'v')
            ->andWhere('v.asset = :asset')
            ->andWhere('v.definition IN (:definitions)')
            ->setParameter('asset', $asset->getId())
            ->setParameter('definitions', $definitionIds)
            ->addOrderBy('v.sequence', 'DESC')
            ->addOrderBy('v.id', 'DESC')
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit);

        return new Paginator(new DoctrinePaginator($queryBuilder->getQuery(), false));
    }
}
