<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Attribute\AttributeTypeRegistry;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeInterface;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeRegistry;
use App\Elasticsearch\Facet\FacetField;
use App\Service\User\IdentityUnavailableException;
use Elastica\Aggregation\Missing;
use Elastica\Query;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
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
        private LoggerInterface $logger,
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
     * The field aggregated by the facet of a built-in attribute, null when the user has no such facet.
     */
    public function getBuiltInFacetField(string $key): ?FacetField
    {
        $builtInAttribute = $this->builtInAttributeRegistry->getBuiltInAttribute($key);
        if (null === $builtInAttribute || !$builtInAttribute->isFacet() || !$builtInAttribute->isEnabled()) {
            return null;
        }

        return new FacetField(
            $builtInAttribute::getKey(),
            $builtInAttribute::getName(),
            $this->attributeTypeRegistry->getStrictType($builtInAttribute->getType()),
            builtIn: $builtInAttribute,
        );
    }

    /**
     * Normalizes the buckets of the values found in a facet (see FacetValueMatcher): the entities are
     * counted by branch, they come with their path instead of their ancestors.
     *
     * @param list<array<string, mixed>> $buckets
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeFoundBuckets(FacetField $facet, array $buckets): array
    {
        if (null !== $facet->builtIn) {
            $buckets = $this->normalizeBuiltInBuckets($facet->builtIn, $buckets);
        }

        return self::filterBuckets($facet->type instanceof EntityAttributeType
            ? $facet->type->normalizeBranchBuckets($buckets)
            : $facet->type->normalizeBuckets($buckets));
    }

    /**
     * @param array<array<string, mixed>|null> $buckets
     *
     * @return list<array<string, mixed>>
     */
    private static function filterBuckets(array $buckets): array
    {
        return array_values(array_filter($buckets, static fn (?array $bucket): bool => null !== $bucket));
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
                $f['buckets'] = $this->normalizeBuiltInBuckets($builtInAttribute, $f['buckets']);
            }

            $type = $this->attributeTypeRegistry->getStrictType($f['meta']['type'] ?? TextAttributeType::NAME);
            try {
                $f['buckets'] = self::filterBuckets($type->normalizeBuckets($f['buckets']));
            } catch (\Throwable $e) {
                $f['buckets'] = $this->recoverBuckets($f['buckets'], sprintf('Error normalizing buckets of the "%s" facet with "%s" type: %s', $k, $type::getName(), $e->getMessage()), (string) $k, $e);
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
     * The buckets as the built-in attribute presents them (labels in place of identifiers…).
     *
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>>
     */
    private function normalizeBuiltInBuckets(BuiltInAttributeInterface $builtInAttribute, array $buckets): array
    {
        try {
            return self::filterBuckets($builtInAttribute->normalizeBuckets($buckets));
        } catch (\Throwable $e) {
            $key = $builtInAttribute::getKey();

            return $this->recoverBuckets($buckets, sprintf('Error normalizing buckets with "%s" facet: %s', $key, $e->getMessage()), $key, $e);
        }
    }

    /**
     * The buckets left to a facet that failed to normalize them: a facet must not break the search
     * it comes with. Normalizing also removes what the user may not see (ancestors of a collection,
     * deleted entities), so the buckets are only kept as Elasticsearch returned them when the
     * identity provider is down, the owners being then listed by their identifier. After any other
     * failure, the facet has no bucket.
     *
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>>
     */
    private function recoverBuckets(array $buckets, string $message, string $facet, \Throwable $e): array
    {
        $identityUnavailable = $e instanceof IdentityUnavailableException;
        // IdentityLookup has already logged the failure of the identity provider as an error
        $this->logger->log($identityUnavailable ? LogLevel::WARNING : LogLevel::ERROR, $message, [
            'facet' => $facet,
            'exception' => $e,
        ]);

        return $identityUnavailable ? $buckets : [];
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
