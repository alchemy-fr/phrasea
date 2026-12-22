<?php

declare(strict_types=1);

namespace App\Elasticsearch\Facet;

final readonly class FacetValueResult implements \JsonSerializable
{
    /**
     * @param list<array<string, mixed>> $buckets in the format of the facets
     * @param bool                       $hasMore whether other values may match
     */
    public function __construct(
        public array $buckets = [],
        public bool $hasMore = false,
    ) {
    }

    /**
     * @return array{buckets: list<array<string, mixed>>, hasMore: bool}
     */
    public function jsonSerialize(): array
    {
        return [
            'buckets' => $this->buckets,
            'hasMore' => $this->hasMore,
        ];
    }
}
