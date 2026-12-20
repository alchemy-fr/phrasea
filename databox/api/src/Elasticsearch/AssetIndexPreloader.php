<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Elasticsearch\Listener\AssetPostTransformListener;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\Attribute;
use App\Repository\Core\AttributeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Loads what the documents of a page of assets need (see AssetPostTransformListener) with
 * a few queries for the whole page, as plain values rather than entities: the attributes
 * (without their face embeddings, unless asked), the embedding of each asset, its rendition
 * definitions, the files of its previous source versions and its declined suggestions.
 *
 * An asset that was not preloaded is read straight from the database, without being kept:
 * the real-time indexing must never get a stale value. Whoever preloads resets afterwards.
 */
final class AssetIndexPreloader implements ResetInterface
{
    /**
     * @var array<string, array{vector: list<float>, model: string}|null>
     */
    private array $embeddings = [];

    /**
     * @var array<string, list<string>>
     */
    private array $renditionDefinitionIds = [];

    /**
     * @var array<string, list<string>>
     */
    private array $fileVersionFileIds = [];

    /**
     * @var array<string, list<array{definitionId: string, value: string}>>
     */
    private array $declinedValues = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeRepository $attributeRepository,
    ) {
    }

    /**
     * @param iterable<object> $objects             the objects of the page, only the assets are preloaded
     * @param bool             $attributeEmbeddings the attributes outlive the indexing when loaded during a
     *                                              request: they must then be loaded whole
     */
    public function preload(iterable $objects, bool $attributeEmbeddings = false): void
    {
        $assetIds = [];
        foreach ($objects as $object) {
            if ($object instanceof Asset) {
                $assetIds[] = $object->getId();
            }
        }
        $assetIds = array_values(array_unique($assetIds));
        if ([] === $assetIds) {
            return;
        }

        $this->attributeRepository->prefetchAssetAttributes($assetIds, withEmbeddings: $attributeEmbeddings);

        foreach ($assetIds as $assetId) {
            $this->embeddings[$assetId] = null;
            $this->renditionDefinitionIds[$assetId] = [];
            $this->fileVersionFileIds[$assetId] = [];
            $this->declinedValues[$assetId] = [];
        }

        foreach ($this->createEmbeddingQuery($assetIds)->getArrayResult() as $row) {
            $this->embeddings[(string) $row['assetId']] = ['vector' => $row['vector'], 'model' => $row['model']];
        }

        foreach ($this->createRenditionQuery($assetIds)->getArrayResult() as $row) {
            $this->renditionDefinitionIds[(string) $row['assetId']][] = (string) $row['definitionId'];
        }

        foreach ($this->createFileVersionQuery($assetIds)->getArrayResult() as $row) {
            $this->fileVersionFileIds[(string) $row['assetId']][] = (string) $row['fileId'];
        }

        foreach ($this->createDeclinedValueQuery($assetIds)->getArrayResult() as $row) {
            if (null !== $entry = self::toDeclinedValue($row)) {
                $this->declinedValues[(string) $row['assetId']][] = $entry;
            }
        }
    }

    /**
     * @return array{vector: list<float>, model: string}|null
     */
    public function getEmbedding(string $assetId): ?array
    {
        if (array_key_exists($assetId, $this->embeddings)) {
            return $this->embeddings[$assetId];
        }

        $row = $this->createEmbeddingQuery([$assetId])->getArrayResult()[0] ?? null;

        return null !== $row ? ['vector' => $row['vector'], 'model' => $row['model']] : null;
    }

    /**
     * @return list<string>
     */
    public function getRenditionDefinitionIds(string $assetId): array
    {
        if (isset($this->renditionDefinitionIds[$assetId])) {
            return $this->renditionDefinitionIds[$assetId];
        }

        return array_map(
            static fn (array $row): string => (string) $row['definitionId'],
            $this->createRenditionQuery([$assetId])->getArrayResult(),
        );
    }

    /**
     * @return list<string>
     */
    public function getFileVersionFileIds(string $assetId): array
    {
        if (isset($this->fileVersionFileIds[$assetId])) {
            return $this->fileVersionFileIds[$assetId];
        }

        return array_map(
            static fn (array $row): string => (string) $row['fileId'],
            $this->createFileVersionQuery([$assetId])->getArrayResult(),
        );
    }

    /**
     * The declined suggestions of the asset, of the enabled definitions.
     *
     * @return list<array{definitionId: string, value: string}>
     */
    public function getDeclinedValues(string $assetId): array
    {
        if (isset($this->declinedValues[$assetId])) {
            return $this->declinedValues[$assetId];
        }

        $values = [];
        foreach ($this->createDeclinedValueQuery([$assetId])->getArrayResult() as $row) {
            if (null !== $entry = self::toDeclinedValue($row)) {
                $values[] = $entry;
            }
        }

        return $values;
    }

    public function reset(): void
    {
        $this->embeddings = [];
        $this->renditionDefinitionIds = [];
        $this->fileVersionFileIds = [];
        $this->declinedValues = [];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{definitionId: string, value: string}|null
     */
    private static function toDeclinedValue(array $row): ?array
    {
        $value = $row['value'] ?? null;
        if (null === $value || '' === $value || mb_strlen((string) $value) > AssetPostTransformListener::VALUE_MAX_LENGTH) {
            return null;
        }

        return ['definitionId' => (string) $row['definitionId'], 'value' => (string) $value];
    }

    /**
     * @param list<string> $assetIds
     */
    private function createDeclinedValueQuery(array $assetIds): Query
    {
        return $this->em->createQueryBuilder()
            ->select('IDENTITY(a.asset) AS assetId', 'IDENTITY(a.definition) AS definitionId', 'a.value')
            ->from(Attribute::class, 'a')
            ->innerJoin('a.definition', 'd')
            ->andWhere('a.asset IN (:ids)')
            ->andWhere('a.status = :declined')
            ->andWhere('d.enabled = true')
            ->setParameter('ids', $assetIds)
            ->setParameter('declined', Attribute::STATUS_DECLINED)
            ->getQuery();
    }

    /**
     * @param list<string> $assetIds
     */
    private function createEmbeddingQuery(array $assetIds): Query
    {
        return $this->em->createQueryBuilder()
            ->select('IDENTITY(e.asset) AS assetId', 'e.vector', 'e.model')
            ->from(AssetEmbedding::class, 'e')
            ->andWhere('e.asset IN (:ids)')
            ->setParameter('ids', $assetIds)
            ->getQuery();
    }

    /**
     * @param list<string> $assetIds
     */
    private function createRenditionQuery(array $assetIds): Query
    {
        return $this->em->createQueryBuilder()
            ->select('IDENTITY(r.asset) AS assetId', 'IDENTITY(r.definition) AS definitionId')
            ->from(AssetRendition::class, 'r')
            ->andWhere('r.asset IN (:ids)')
            ->andWhere('r.definition IS NOT NULL')
            ->setParameter('ids', $assetIds)
            ->getQuery();
    }

    /**
     * @param list<string> $assetIds
     */
    private function createFileVersionQuery(array $assetIds): Query
    {
        return $this->em->createQueryBuilder()
            ->select('IDENTITY(v.asset) AS assetId', 'IDENTITY(v.file) AS fileId')
            ->from(AssetFileVersion::class, 'v')
            ->andWhere('v.asset IN (:ids)')
            ->setParameter('ids', $assetIds)
            ->getQuery();
    }
}
