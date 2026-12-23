<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Attribute\AttributeEntriesValidator;
use App\Attribute\AttributeInterface;
use App\Attribute\AttributeValueChecker;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\OperationTask\RunContext;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Checks the stored values of an attribute definition again, against its type and its limits: the "invalid"
 * flag of each value (suggestions included) is set or cleared accordingly. An invalid value is left out of
 * the search index.
 *
 * Plain SQL by batches of assets: no attribute version nor audit log entry is written. Only the values whose
 * flag changes are written, and only their assets are indexed again.
 */
final readonly class AttributeValuesRevalidator
{
    private const int LISTED_ASSETS = 20;

    public function __construct(
        private EntityManagerInterface $em,
        private SearchIndexer $searchIndexer,
        private AttributeValueChecker $valueChecker,
        private int $batchSize = 200,
    ) {
    }

    public function revalidate(AttributeDefinition $definition, RunContext $context): void
    {
        $definitionId = $definition->getId();
        $connection = $this->em->getConnection();

        $context->start((int) $connection->fetchOne(
            sprintf('SELECT COUNT(DISTINCT asset_id) FROM %s WHERE definition_id = :definition', $this->getTable()),
            ['definition' => $definitionId],
        ));

        $checked = $marked = $restored = $outOfBounds = 0;
        $outOfBoundsAssetIds = [];
        $lastAssetId = null;
        // Paginated on the assets: the number of values of an asset is judged on all of them
        while ([] !== $assetIds = $this->getNextAssetIds($connection, $definitionId, $lastAssetId)) {
            $lastAssetId = $assetIds[array_key_last($assetIds)];

            $result = $connection->transactional(fn (): array => $this->revalidateAssets($definition, $assetIds));
            if ([] !== $result['assetIds']) {
                $this->searchIndexer->scheduleObjectsIndex(Asset::class, $result['assetIds'], Operation::Upsert);
            }

            $checked += $result['checked'];
            $marked += $result['marked'];
            $restored += $result['restored'];
            foreach ($result['entriesOutOfBounds'] as $assetId) {
                ++$outOfBounds;
                if (count($outOfBoundsAssetIds) < self::LISTED_ASSETS) {
                    $outOfBoundsAssetIds[] = $assetId;
                }
            }
            $context->advance(count($assetIds));
        }

        $output = $context->getOutput();
        $output->writeln(sprintf(
            'Checked %d value(s): %d flagged as invalid, %d no longer invalid.',
            $checked,
            $marked,
            $restored,
        ));
        if ($definition->hasEntriesLimits()) {
            $output->writeln(sprintf(
                '%d filled asset(s) with a number of values out of bounds (the assets without any value are not counted).',
                $outOfBounds,
            ));
            if ([] !== $outOfBoundsAssetIds) {
                $output->writeln(sprintf(
                    '%s: %s',
                    $outOfBounds > count($outOfBoundsAssetIds) ? sprintf('First %d', count($outOfBoundsAssetIds)) : 'Assets',
                    implode(', ', $outOfBoundsAssetIds),
                ));
            }
        }
        $context->finish();
    }

    /**
     * Sets the "invalid" flag of the values of these assets, without indexing them.
     *
     * @param string[] $assetIds
     *
     * @return array{checked: int, marked: int, restored: int, assetIds: list<string>, entriesOutOfBounds: list<string>} the numbers of values checked, flagged and no longer flagged, the assets with a changed value, and the filled assets whose number of values is out of bounds
     */
    public function revalidateAssets(AttributeDefinition $definition, array $assetIds): array
    {
        $result = ['checked' => 0, 'marked' => 0, 'restored' => 0, 'assetIds' => [], 'entriesOutOfBounds' => []];
        if ([] === $assetIds) {
            return $result;
        }

        $connection = $this->em->getConnection();
        $rows = $connection->fetchAllAssociative(
            sprintf('SELECT id, asset_id, locale, value, invalid, status FROM %s WHERE definition_id = :definition AND asset_id IN (:assets)', $this->getTable()),
            ['definition' => $definition->getId(), 'assets' => array_values($assetIds)],
            ['assets' => ArrayParameterType::STRING],
        );

        $flagged = $restored = [];
        $changedAssetIds = [];
        $counts = [];
        foreach ($rows as $row) {
            $assetId = (string) $row['asset_id'];
            if (Attribute::STATUS_VALID === (int) $row['status']) {
                $locale = AttributeInterface::NO_LOCALE === $row['locale'] ? '' : (string) $row['locale'];
                $counts[$assetId][$locale] = ($counts[$assetId][$locale] ?? 0) + 1;
            }
            if (null === $row['value']) {
                continue;
            }

            ++$result['checked'];
            $isInvalid = $this->isInvalid($definition, (string) $row['value']);
            if ($isInvalid === (bool) $row['invalid']) {
                continue;
            }

            if ($isInvalid) {
                $flagged[] = (string) $row['id'];
            } else {
                $restored[] = (string) $row['id'];
            }
            $changedAssetIds[$assetId] = true;
        }

        foreach ([[$flagged, true], [$restored, false]] as [$ids, $isInvalid]) {
            if ([] !== $ids) {
                $connection->executeStatement(
                    sprintf('UPDATE %s SET invalid = :invalid WHERE id IN (:ids)', $this->getTable()),
                    ['invalid' => $isInvalid, 'ids' => $ids],
                    ['invalid' => Types::BOOLEAN, 'ids' => ArrayParameterType::STRING],
                );
            }
        }
        $result['marked'] = count($flagged);
        $result['restored'] = count($restored);

        $result['assetIds'] = array_map(strval(...), array_keys($changedAssetIds));
        foreach ($counts as $assetId => $assetCounts) {
            if ([] !== AttributeEntriesValidator::getBoundsErrors($definition, $assetCounts)) {
                $result['entriesOutOfBounds'][] = (string) $assetId;
            }
        }

        return $result;
    }

    private function isInvalid(AttributeDefinition $definition, string $dbValue): bool
    {
        try {
            return null !== $this->valueChecker->getDbValueErrors($definition, $dbValue);
        } catch (\InvalidArgumentException) {
            // A value its type cannot even read
            return true;
        }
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

    private function getTable(): string
    {
        return $this->em->getClassMetadata(Attribute::class)->getTableName();
    }
}
