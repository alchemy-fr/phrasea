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
 * The hierarchy placeholders only (true) or excluded (false). Declared with `castToNativeType`: the value is a bool.
 */
final class EntityPlaceholderFilter implements FilterInterface, OpenApiParameterFilterInterface, ElasticsearchFilterInterface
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
        $placeholder = $context['parameter']->getValue(null);
        if (!\is_bool($placeholder)) {
            return;
        }

        $parameterName = $queryNameGenerator->generateParameterName('placeholder');
        $queryBuilder
            ->andWhere(sprintf('%s.placeholder = :%s', $queryBuilder->getRootAliases()[0], $parameterName))
            ->setParameter($parameterName, $placeholder);
    }

    public function applyToElasticsearch(SearchQuery $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $placeholder = $context['parameter']->getValue(null);
        if (true === $placeholder) {
            $query->bool->addFilter(new Query\Term(['placeholder' => true]));
        } elseif (false === $placeholder) {
            self::excludePlaceholders($query);
        }
    }

    public static function excludePlaceholders(SearchQuery $query): void
    {
        // Documents indexed before the hierarchies have no "placeholder" field
        $query->bool->addMustNot(new Query\Term(['placeholder' => true]));
    }
}
