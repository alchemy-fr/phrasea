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
 * The direct children of an attribute entity (ID or IRI), ordered by position on the ORM.
 */
final class EntityParentFilter implements FilterInterface, OpenApiParameterFilterInterface, ElasticsearchFilterInterface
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
        if (null === $parentId = self::getId($context['parameter'])) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $parameterName = $queryNameGenerator->generateParameterName('parent');
        $queryBuilder
            ->andWhere(sprintf('%s.parent = :%s', $alias, $parameterName))
            ->setParameter($parameterName, $parentId)
            ->addOrderBy(sprintf('%s.position', $alias), 'ASC');
    }

    public function applyToElasticsearch(SearchQuery $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (null === $parentId = self::getId($context['parameter'])) {
            return;
        }

        $query->bool->addFilter(new Query\Term(['parentId' => $parentId]));
    }
}
