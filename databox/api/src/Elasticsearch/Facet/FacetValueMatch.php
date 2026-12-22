<?php

declare(strict_types=1);

namespace App\Elasticsearch\Facet;

/**
 * How the values of a facet matching a text are aggregated.
 */
final readonly class FacetValueMatch
{
    /**
     * @param string                   $field       the aggregated ES field
     * @param string|list<string>|null $include     a regular expression or the exact values to aggregate, null for every value
     * @param int                      $size        the number of values to aggregate
     * @param string|null              $labelFilter the text the labels of the aggregated values must contain, null when $include is enough
     */
    public function __construct(
        public string $field,
        public string|array|null $include,
        public int $size,
        public ?string $labelFilter = null,
    ) {
    }
}
