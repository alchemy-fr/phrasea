<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\OperationTask\RunContext;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Copies the values (suggestions included) of an attribute definition to another one, for every
 * asset having no value yet on the latter: an asset is never filled twice, a copy can be run again.
 *
 * Plain SQL by batches of assets: no attribute version nor audit log entry is written.
 */
final readonly class AttributeValuesCopier
{
    private const int INSERT_SIZE = 500;

    /**
     * Fields given their own value on the copy.
     */
    private const array GENERATED_FIELDS = ['id', 'definition', 'createdAt', 'updatedAt'];

    /**
     * The embedding is the face signature behind a person value: it belongs to the definition
     * the face recognition integration is configured on.
     */
    private const array IGNORED_FIELDS = ['embedding'];

    public function __construct(
        private EntityManagerInterface $em,
        private SearchIndexer $searchIndexer,
        private int $batchSize = 200,
    ) {
    }

    public function copy(AttributeDefinition $source, AttributeDefinition $target, RunContext $context): void
    {
        $sourceId = $source->getId();
        $targetId = $target->getId();
        $connection = $this->em->getConnection();

        $context->start((int) $connection->fetchOne(
            sprintf('SELECT COUNT(DISTINCT asset_id) FROM %s WHERE definition_id = :definition', $this->getTable()),
            ['definition' => $sourceId],
        ));

        $valueCount = $copiedAssetCount = $skippedAssetCount = 0;
        $lastAssetId = null;
        // Paginated on the assets: the values of an asset must all be in the same batch
        while ([] !== $assetIds = $this->getNextAssetIds($connection, $sourceId, $lastAssetId)) {
            $lastAssetId = $assetIds[array_key_last($assetIds)];

            [$copiedAssetIds, $copiedValueCount] = $connection->transactional(
                fn (): array => $this->copyBatch($connection, $sourceId, $targetId, $assetIds),
            );

            if ([] !== $copiedAssetIds) {
                $this->searchIndexer->scheduleObjectsIndex(Asset::class, $copiedAssetIds, Operation::Upsert);
            }

            $valueCount += $copiedValueCount;
            $copiedAssetCount += count($copiedAssetIds);
            $skippedAssetCount += count($assetIds) - count($copiedAssetIds);
            $context->advance(count($assetIds));
        }

        $context->getOutput()->writeln(sprintf(
            'Copied %d value(s) of %d asset(s), %d asset(s) skipped (already filled).',
            $valueCount,
            $copiedAssetCount,
            $skippedAssetCount,
        ));
        $context->finish();
    }

    /**
     * @return list<string>
     */
    private function getNextAssetIds(Connection $connection, string $definitionId, ?string $afterId): array
    {
        $queryBuilder = $connection->createQueryBuilder()
            ->select('DISTINCT asset_id')
            ->from($this->getTable())
            ->andWhere('definition_id = :definition')
            ->setParameter('definition', $definitionId)
            ->orderBy('asset_id', 'ASC')
            ->setMaxResults($this->batchSize);

        if (null !== $afterId) {
            $queryBuilder
                ->andWhere('asset_id > :after')
                ->setParameter('after', $afterId);
        }

        return array_map(strval(...), $queryBuilder->fetchFirstColumn());
    }

    /**
     * @param list<string> $assetIds
     *
     * @return array{list<string>, int} the assets filled, and the number of values copied
     */
    private function copyBatch(Connection $connection, string $sourceId, string $targetId, array $assetIds): array
    {
        $filledAssetIds = $connection->fetchFirstColumn(
            sprintf('SELECT DISTINCT asset_id FROM %s WHERE definition_id = :definition AND asset_id IN (:assets)', $this->getTable()),
            ['definition' => $targetId, 'assets' => $assetIds],
            ['assets' => ArrayParameterType::STRING],
        );
        $assetIds = array_values(array_diff($assetIds, $filledAssetIds));
        if ([] === $assetIds) {
            return [[], 0];
        }

        $copiedColumns = $this->getCopiedColumns();
        $rows = $connection->fetchAllAssociative(
            sprintf(
                'SELECT %s FROM %s WHERE definition_id = :definition AND asset_id IN (:assets)',
                implode(', ', array_keys($copiedColumns)),
                $this->getTable(),
            ),
            ['definition' => $sourceId, 'assets' => $assetIds],
            ['assets' => ArrayParameterType::STRING],
        );
        foreach (array_chunk($rows, self::INSERT_SIZE) as $chunk) {
            $this->insert($connection, $targetId, $copiedColumns, $chunk);
        }

        return [array_values(array_unique(array_column($rows, 'asset_id'))), count($rows)];
    }

    /**
     * @param array<string, string>                $copiedColumns
     * @param non-empty-list<array<string, mixed>> $rows
     */
    private function insert(Connection $connection, string $targetId, array $copiedColumns, array $rows): void
    {
        $columns = [
            'id' => Types::STRING,
            'definition_id' => Types::STRING,
            'created_at' => Types::DATETIME_IMMUTABLE,
            'updated_at' => Types::DATETIME_IMMUTABLE,
            ...$copiedColumns,
        ];
        $now = new \DateTimeImmutable();

        $params = [];
        foreach ($rows as $row) {
            array_push($params, Uuid::uuid4()->toString(), $targetId, $now, $now);
            foreach (array_keys($copiedColumns) as $column) {
                $params[] = $row[$column];
            }
        }

        $connection->executeStatement(
            sprintf(
                'INSERT INTO %s (%s) VALUES %s',
                $this->getTable(),
                implode(', ', array_keys($columns)),
                implode(', ', array_fill(0, count($rows), '('.implode(', ', array_fill(0, count($columns), '?')).')')),
            ),
            $params,
            array_merge(...array_fill(0, count($rows), array_values($columns))),
        );
    }

    /**
     * Every column of the values, from the mapping so that a new field is copied as well.
     *
     * The database values are written back as they are (JSON included), but for the booleans,
     * which PostgreSQL refuses as strings.
     *
     * @return array<string, string> the DBAL types, by column
     */
    private function getCopiedColumns(): array
    {
        $metadata = $this->em->getClassMetadata(Attribute::class);
        $ignoredFields = [...self::GENERATED_FIELDS, ...self::IGNORED_FIELDS];

        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            if (!in_array($field, $ignoredFields, true)) {
                $columns[$metadata->getColumnName($field)] = Types::BOOLEAN === $metadata->getTypeOfField($field) ? Types::BOOLEAN : Types::STRING;
            }
        }
        foreach ($metadata->getAssociationNames() as $association) {
            if ($metadata->isAssociationWithSingleJoinColumn($association) && !in_array($association, $ignoredFields, true)) {
                $columns[$metadata->getSingleAssociationJoinColumnName($association)] = Types::STRING;
            }
        }

        return $columns;
    }

    private function getTable(): string
    {
        return $this->em->getClassMetadata(Attribute::class)->getTableName();
    }
}
