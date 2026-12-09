<?php

declare(strict_types=1);

namespace App\Elasticsearch;

/**
 * Where the time of a search goes, in milliseconds.
 */
final readonly class SearchTimings
{
    /**
     * @param float                     $search  the whole search: the Elasticsearch requests, then the loading and the access check of the hits
     * @param float                     $es      the HTTP round trips to Elasticsearch (network and response decoding included)
     * @param int|null                  $took    the time Elasticsearch reports having spent on the requests, null when none reported it
     * @param array<string, mixed>|null $profile the "profile" section of the response, when the search was profiled
     */
    public function __construct(
        public float $search,
        public float $es,
        public ?int $took,
        public ?array $profile = null,
    ) {
    }

    /**
     * @return array{search: float, es: float, took: int|null}
     */
    public function toArray(): array
    {
        return [
            'search' => round($this->search, 1),
            'es' => round($this->es, 1),
            'took' => $this->took,
        ];
    }
}
