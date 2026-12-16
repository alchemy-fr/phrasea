<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Attribute\AttributeTypeRegistry;
use App\Attribute\Type\TextAttributeType;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeRegistry;
use Elastica\Aggregation\Missing;
use Elastica\Query;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FacetHandler
{
    public const string MISSING_SUFFIX = '::missing';

    /**
     * Name of the aggregation nested in a filter aggregation that restricts a facet to some documents.
     */
    public const string VISIBLE_AGG = '_visible';

    public function __construct(
        private BuiltInAttributeRegistry $builtInAttributeRegistry,
        private AttributeTypeRegistry $attributeTypeRegistry,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return string[] the facets whose missing count is deduced from their buckets (see countMissing())
     */
    public function addBuiltInFacets(Query $query): array
    {
        $deducedMissing = [];
        foreach ($this->builtInAttributeRegistry->getAll() as $item) {
            if (!$item->isFacet() || !$item->isEnabled()) {
                continue;
            }

            $item->buildFacet($query, $this->translator);
            if (!$item->includesMissing()) {
                continue;
            }

            if ($item->isMultiple()) {
                $missingAgg = new Missing($item::getKey().self::MISSING_SUFFIX, $item::getName());
                $query->addAggregation($missingAgg);
            } else {
                $deducedMissing[] = $item::getKey();
            }
        }

        return $deducedMissing;
    }

    /**
     * @param array<string, mixed> $facets
     * @param string[]             $deducedMissing the facets of single-valued fields that have no "missing" aggregation
     * @param int                  $total          the number of documents matching the search
     *
     * @return array<string, mixed>
     */
    public function normalizeBuckets(array $facets, array $deducedMissing = [], int $total = 0): array
    {
        $missing = [];
        $mergedFacets = [];
        foreach ($facets as $k => $f) {
            $scope = $total;
            if (isset($f[self::VISIBLE_AGG])) {
                $scope = $f['doc_count'];
                $f = $f[self::VISIBLE_AGG];
            }

            if (\in_array($k, $deducedMissing, true) && null !== $count = self::countMissing($f, $scope)) {
                $missing[$k] = $count;
            }

            if (str_ends_with((string) $k, self::MISSING_SUFFIX)) {
                $k = substr((string) $k, 0, -strlen(self::MISSING_SUFFIX));

                $missing[$k] = $f['doc_count'];

                continue;
            }

            $builtInAttribute = $this->builtInAttributeRegistry->getBuiltInAttribute($k);
            if ($builtInAttribute) {
                try {
                    $f['buckets'] = array_values(array_filter($builtInAttribute->normalizeBuckets($f['buckets']), fn ($value): bool => null !== $value));
                } catch (\Throwable $e) {
                    throw new \Exception(sprintf('Error normalizing buckets with "%s" facet: %s', $builtInAttribute::getKey(), $e->getMessage()), 0, $e);
                }
            }

            $type = $this->attributeTypeRegistry->getStrictType($f['meta']['type'] ?? TextAttributeType::NAME);
            try {
                $f['buckets'] = array_values(array_filter($type->normalizeBuckets($f['buckets']), fn ($value): bool => null !== $value));
            } catch (\Throwable $e) {
                throw new \Exception(sprintf('Error normalizing buckets of the "%s" facet with "%s" type: %s', $k, $type::getName(), $e->getMessage()), 0, $e);
            }

            if (ESFacetInterface::TYPE_TEXT !== $widget = $type->getFacetType()) {
                $f['meta']['widget'] = $widget;
            }

            $mergedFacets[$k] = $f;
        }

        foreach ($missing as $k => $count) {
            $mergedFacets[$k]['missing_count'] = $count;
        }

        return $mergedFacets;
    }

    /**
     * The documents without a value, out of the $scope documents aggregated, for a single-valued
     * field: each document with a value is in exactly one bucket, returned or not. A "missing"
     * aggregation would walk every matching document a second time for the same number.
     *
     * @param array<string, mixed> $facet the response of a terms or auto_date_histogram aggregation
     *
     * @return int|null null when the aggregation does not count every document with a value
     */
    private static function countMissing(array $facet, int $scope): ?int
    {
        if (!isset($facet['sum_other_doc_count']) && !isset($facet['interval'])) {
            return null;
        }

        $withValue = ($facet['sum_other_doc_count'] ?? 0) + array_sum(array_column($facet['buckets'] ?? [], 'doc_count'));

        return max(0, $scope - $withValue);
    }
}
