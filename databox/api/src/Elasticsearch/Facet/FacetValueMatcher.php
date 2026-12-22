<?php

declare(strict_types=1);

namespace App\Elasticsearch\Facet;

use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Elasticsearch\AttributeEntitySearch;
use App\Elasticsearch\BuiltInAttribute\CollectionBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\FileExtensionBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\FileTypeBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\OwnerBuiltInAttribute;
use App\Elasticsearch\CollectionSearch;
use App\Entity\Core\AttributeDefinition;

/**
 * Chooses how to find the values of a facet whose label matches a text.
 */
final readonly class FacetValueMatcher
{
    public const int MAX_VALUES = 50;

    /**
     * The values aggregated when their label is only known once they are normalized.
     */
    private const int LABELLED_VALUES = 1000;

    /**
     * The IDs of the owners are sent to Keycloak in a URL.
     */
    private const int OWNER_VALUES = 200;

    /**
     * The built-in attributes whose indexed values are their labels.
     */
    private const array RAW_BUILT_INS = [
        FileTypeBuiltInAttribute::KEY,
        FileExtensionBuiltInAttribute::KEY,
    ];

    public function __construct(
        private CollectionSearch $collectionSearch,
        private AttributeEntitySearch $attributeEntitySearch,
    ) {
    }

    /**
     * @param string[]             $groupIds
     * @param array<string, mixed> $options  the search options
     *
     * @return FacetValueMatch|null null when no value matches
     *
     * @throws \InvalidArgumentException the text cannot be searched
     */
    public function match(FacetField $facet, string $search, ?string $userId, array $groupIds, array $options = []): ?FacetValueMatch
    {
        // One more than returned, to know whether there are others
        $size = self::MAX_VALUES + 1;

        if (CollectionBuiltInAttribute::KEY === $facet->key) {
            $paths = $this->collectionSearch->findPathsByName($userId, $groupIds, $search, $options['workspaces'] ?? null);

            return [] !== $paths ? new FacetValueMatch($facet->getAggregationField(), $paths, $size) : null;
        }

        if ($facet->type instanceof EntityAttributeType) {
            $listIds = array_values(array_unique(array_filter(array_map(
                static fn (AttributeDefinition $definition): ?string => $definition->getEntityList()?->getId(),
                $facet->definitions,
            ))));
            $ids = $this->attributeEntitySearch->findIdsByLabel($listIds, $search);

            return [] !== $ids ? new FacetValueMatch($facet->field.'.'.EntityAttributeType::BRANCH_FIELD, $ids, $size) : null;
        }

        $isRaw = null !== $facet->builtIn
            ? in_array($facet->key, self::RAW_BUILT_INS, true)
            : $facet->type instanceof TextAttributeType || $facet->type instanceof KeywordAttributeType;
        if ($isRaw) {
            $regexp = ContainsPattern::toRegexp($search) ?? throw new \InvalidArgumentException('The searched text is too long');

            return new FacetValueMatch($facet->getAggregationField(), $regexp, $size);
        }

        return new FacetValueMatch(
            $facet->getAggregationField(),
            null,
            OwnerBuiltInAttribute::KEY === $facet->key ? self::OWNER_VALUES : self::LABELLED_VALUES,
            $search,
        );
    }
}
