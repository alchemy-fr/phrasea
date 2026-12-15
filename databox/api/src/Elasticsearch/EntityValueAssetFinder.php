<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Attribute\AttributeInterface;
use Elastica\Index;
use Elastica\Query;
use Elastica\Scroll;

/**
 * Finds in the asset index the assets holding values of entity definitions, for their reindexing: the raw values
 * (AttributeInterface::VALUES_FIELD) carry every attribute row, approved entity or not, whatever its locale.
 * No right applies: this is no listing for a user.
 */
final readonly class EntityValueAssetFinder
{
    private const int PAGE_SIZE = 1000;

    /**
     * Entity IDs per query, well below the max_terms_count of the index (65536).
     */
    private const int TERMS_CHUNK_SIZE = 10000;

    public function __construct(
        private Index $assetIndex,
    ) {
    }

    /**
     * IDs of the assets holding a value of the definitions (one of the given entities when given), page by page.
     * An asset holding several of the entities may come in more than one page.
     *
     * @param string[]      $definitionIds
     * @param string[]|null $entityIds     null: any value
     *
     * @return iterable<string[]>
     */
    public function iterateAssetIds(array $definitionIds, ?array $entityIds = null): iterable
    {
        if (empty($definitionIds) || (null !== $entityIds && empty($entityIds))) {
            return;
        }

        $chunks = null === $entityIds ? [null] : array_chunk(array_values(array_unique($entityIds)), self::TERMS_CHUNK_SIZE);
        foreach ($chunks as $chunk) {
            $query = new Query($this->createQuery($definitionIds, $chunk));
            $query->setSize(self::PAGE_SIZE);
            $query->setSource(false);
            // The scroll stops after the pages of the total hits, which ES caps at 10000 by default
            $query->setTrackTotalHits(true);

            foreach (new Scroll($this->assetIndex->createSearch($query), '1m') as $resultSet) {
                $ids = array_map(static fn ($result): string => (string) $result->getId(), $resultSet->getResults());
                if (!empty($ids)) {
                    yield $ids;
                }
            }
        }
    }

    /**
     * @param string[]      $definitionIds
     * @param string[]|null $entityIds
     */
    private function createQuery(array $definitionIds, ?array $entityIds): Query\Nested
    {
        $field = AttributeInterface::VALUES_FIELD;
        $valueQuery = new Query\BoolQuery();
        $valueQuery->addFilter(new Query\Terms($field.'.definitionId', array_values($definitionIds)));
        if (null !== $entityIds) {
            $valueQuery->addFilter(new Query\Terms($field.'.value', $entityIds));
        }

        $nested = new Query\Nested();
        $nested->setPath($field);
        $nested->setQuery($valueQuery);

        return $nested;
    }
}
