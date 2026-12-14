<?php

declare(strict_types=1);

namespace App\Api\Filter\Hierarchy;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use App\Elasticsearch\Filter\ElasticsearchFilterInterface;
use App\Elasticsearch\Filter\SearchQuery;
use App\Entity\Core\AttributeDefinition;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Elastica\Query;

/**
 * The entities a value of an attribute definition (ID or IRI) may reference: those of its entity list without the
 * placeholders, within its hierarchy depths when it is bound to them. Nothing for a definition without list.
 */
final class EntityDefinitionFilter implements FilterInterface, OpenApiParameterFilterInterface, ElasticsearchFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;
    use HierarchyParameterTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function apply(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $parameter = $context['parameter'];
        if (null === self::getId($parameter)) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $definition = $this->findDefinition($parameter);
        if (null === $definition) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $listParameter = $queryNameGenerator->generateParameterName('definitionList');
        $queryBuilder
            ->andWhere(sprintf('%s.list = :%s', $alias, $listParameter))
            ->setParameter($listParameter, $definition->getEntityList()?->getId())
            ->andWhere(sprintf('%s.placeholder = false', $alias));
        if (!$definition->hasHierarchyDepthBounds()) {
            return;
        }

        if (null !== $min = $definition->getEntityHierarchyDepthMin()) {
            $minParameter = $queryNameGenerator->generateParameterName('definitionMinDepth');
            $queryBuilder->andWhere(sprintf('%s.hierarchyDepth >= :%s', $alias, $minParameter))->setParameter($minParameter, $min);
        }
        if (null !== $max = $definition->getEntityHierarchyDepthMax()) {
            $maxParameter = $queryNameGenerator->generateParameterName('definitionMaxDepth');
            $queryBuilder->andWhere(sprintf('%s.hierarchyDepth <= :%s', $alias, $maxParameter))->setParameter($maxParameter, $max);
        }
    }

    public function applyToElasticsearch(SearchQuery $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'];
        if (null === self::getId($parameter)) {
            return;
        }

        $definition = $this->findDefinition($parameter);
        if (null === $definition) {
            $query->bool->addMustNot(new Query\MatchAll());

            return;
        }

        $query->bool->addFilter(new Query\Term(['listId' => $definition->getEntityList()?->getId()]));
        EntityPlaceholderFilter::excludePlaceholders($query);
        if (!$definition->hasHierarchyDepthBounds()) {
            return;
        }

        $query->bool->addFilter(new Query\Range('depth', array_filter([
            'gte' => $definition->getEntityHierarchyDepthMin(),
            'lte' => $definition->getEntityHierarchyDepthMax(),
        ], static fn (?int $v): bool => null !== $v)));
    }

    /**
     * The definition, when it references an entity list.
     */
    private function findDefinition(Parameter $parameter): ?AttributeDefinition
    {
        $definition = $this->em->find(AttributeDefinition::class, self::getId($parameter));

        return $definition instanceof AttributeDefinition && null !== $definition->getEntityList() ? $definition : null;
    }
}
