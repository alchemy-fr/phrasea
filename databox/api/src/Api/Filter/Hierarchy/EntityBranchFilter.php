<?php

declare(strict_types=1);

namespace App\Api\Filter\Hierarchy;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use App\Elasticsearch\Filter\ElasticsearchFilterInterface;
use App\Elasticsearch\Filter\SearchQuery;
use Doctrine\ORM\QueryBuilder;
use Elastica\Query;

/**
 * The descendants of an attribute entity (ID or IRI), itself excluded.
 */
final class EntityBranchFilter implements FilterInterface, OpenApiParameterFilterInterface, ElasticsearchFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;
    use HierarchyParameterTrait;

    public function apply(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if (null === $branchId = self::getId($context['parameter'])) {
            return;
        }

        $parameterName = $queryNameGenerator->generateParameterName('branch');
        $queryBuilder
            ->andWhere(sprintf('ENTITY_DESCENDANT_OF(%s.id, :%s) = true', $queryBuilder->getRootAliases()[0], $parameterName))
            ->setParameter($parameterName, $branchId);
    }

    public function applyToElasticsearch(SearchQuery $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (null === $branchId = self::getId($context['parameter'])) {
            return;
        }

        $query->bool->addFilter(new Query\Term(['ancestorIds' => $branchId]));
    }
}
