<?php

declare(strict_types=1);

namespace App\Repository\Core;

use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @extends ServiceEntityRepository<Attribute>
 */
class AttributeRepository extends ServiceEntityRepository
{
    private const string CACHE_KEY_PREFIX = 'a.';

    private readonly CacheInterface $attributeCache;

    public function __construct(
        ManagerRegistry $registry,
        TemporaryCacheFactory $cacheFactory,
    ) {
        parent::__construct($registry, Attribute::class);
        $this->attributeCache = $cacheFactory->createCache();
    }

    /**
     * The other valid values of the attribute (in its locale when translatable): a suggestion is
     * not a value of the asset.
     *
     * @return Attribute[]
     */
    public function getDuplicates(Attribute $attribute): array
    {
        $definition = $attribute->getDefinition();

        $queryBuilder = $this
            ->createQueryBuilder('a')
            ->select('a')
            ->andWhere('a.definition = :definition')
            ->andWhere('a.asset = :asset')
            ->andWhere('a.id != :id')
            ->andWhere('a.status = :status')
            ->setParameter('definition', $definition->getId())
            ->setParameter('asset', $attribute->getAsset()->getId())
            ->setParameter('id', $attribute->getId())
            ->setParameter('status', Attribute::STATUS_VALID);

        if ($definition->isTranslatable()) {
            $queryBuilder
                ->andWhere('a.locale = :locale')
                ->setParameter('locale', $attribute->getLocale())
            ;
        }

        return $queryBuilder
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Attribute[]
     */
    private function getAssetAttributes(string $assetId): array
    {
        return $this
            ->createAssetAttributesQueryBuilder()
            ->andWhere('a.asset = :asset')
            ->setParameter('asset', $assetId)
            ->getQuery()
            ->getResult();
    }

    /**
     * The suggestions of an asset (values waiting for a review, or declined), of the enabled
     * definitions, in the order of the asset values.
     *
     * @param int[] $statuses
     *
     * @return Attribute[]
     */
    public function getAssetAttributeSuggestions(string $assetId, array $statuses = [Attribute::STATUS_REVIEW_PENDING]): array
    {
        if ([] === $statuses) {
            return [];
        }

        /** @var Attribute[] $attributes */
        $attributes = $this
            ->createAssetAttributesQueryBuilder($statuses)
            ->andWhere('a.asset = :asset')
            ->setParameter('asset', $assetId)
            ->getQuery()
            ->getResult();

        return array_values(array_filter($attributes, static fn (Attribute $attribute): bool => $attribute->isValidValue()));
    }

    /**
     * Only the valid values by default: the suggestions (review pending, declined) are not values
     * of the asset, they are neither indexed, shown nor exported.
     *
     * @param int[] $statuses
     */
    private function createAssetAttributesQueryBuilder(array $statuses = [Attribute::STATUS_VALID]): QueryBuilder
    {
        return $this
            ->createQueryBuilder('a')
            ->select('a, d')
            ->andWhere('d.enabled = true')
            ->andWhere('a.status IN (:statuses)')
            ->setParameter('statuses', $statuses)
            ->innerJoin('a.definition', 'd')
            ->addOrderBy('d.position', 'ASC')
            ->addOrderBy('d.name', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->addOrderBy('a.value', 'ASC')
            ->addOrderBy('a.id', 'ASC')
        ;
    }

    /**
     * Load the attributes of many assets in a single query and fill the
     * per-request cache used by getCachedAssetAttributes().
     *
     * Without the embeddings, the attributes are partial objects whose embedding (a face
     * signature: hundreds of floats to decode, never indexed) is only loaded if read, with
     * one query per attribute. Only for the indexing: the attributes stay in the cache and
     * the identity map until they are cleared.
     *
     * @param string[] $assetIds
     */
    public function prefetchAssetAttributes(array $assetIds, bool $withEmbeddings = true): void
    {
        $assetIds = array_values(array_unique($assetIds));
        if (empty($assetIds)) {
            return;
        }

        $queryBuilder = $this->createAssetAttributesQueryBuilder()
            ->andWhere('a.asset IN (:assets)')
            ->setParameter('assets', $assetIds);
        if (!$withEmbeddings) {
            // Every other field, so that a field added later is loaded
            $fields = array_diff($this->getClassMetadata()->getFieldNames(), ['embedding']);
            $queryBuilder->select(sprintf('PARTIAL a.{%s}, d', implode(', ', $fields)));
        }

        $byAsset = array_fill_keys($assetIds, []);
        /** @var Attribute $attribute */
        foreach ($queryBuilder->getQuery()->getResult() as $attribute) {
            if ($attribute->isValidValue()) {
                $byAsset[$attribute->getAsset()->getId()][] = $attribute;
            }
        }

        foreach ($byAsset as $assetId => $attributes) {
            $this->attributeCache->get(self::CACHE_KEY_PREFIX.$assetId, fn (): array => $attributes);
        }
    }

    public function resetAssetCache(Asset $asset): void
    {
        $this->attributeCache->delete(self::CACHE_KEY_PREFIX.$asset->getId());
    }

    /**
     * @return Attribute[]
     */
    public function getCachedAssetAttributes(string $assetId): array
    {
        return $this->attributeCache->get(self::CACHE_KEY_PREFIX.$assetId, fn (): array => array_filter($this->getAssetAttributes($assetId), fn (Attribute $attribute): bool => $attribute->isValidValue()));
    }

    /**
     * The attribute values carrying an embedding in the definition (the faces of the workspace),
     * oldest first, as plain rows: without $ids, these scans go through every face of the workspace.
     * The faces of the trashed assets are included: they still show their person.
     *
     * @param string[]|null $ids only these faces (e.g. the nearest ones found by FaceIndex)
     *
     * @return iterable<array{id: string, asset: string, value: string, origin: int, confidence: float, vector: float[]}>
     */
    public function iterateEmbeddings(string $definitionId, ?string $excludeAssetId = null, ?array $ids = null): iterable
    {
        if ([] === $ids) {
            return;
        }

        $qb = $this->createEmbeddingsQueryBuilder($definitionId, $excludeAssetId, $ids, withTrashed: true)
            ->select('a.id', 'IDENTITY(a.asset) AS assetId', 'a.value', 'a.origin', 'a.confidence', 'a.embedding');

        foreach ($qb->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY) as $row) {
            yield [
                'id' => (string) $row['id'],
                'asset' => (string) $row['assetId'],
                'value' => (string) $row['value'],
                'origin' => (int) $row['origin'],
                'confidence' => (float) $row['confidence'],
                'vector' => $row['embedding']['v'] ?? [],
            ];
        }
    }

    /**
     * The attribute values carrying an embedding in the definition that were not set by a user,
     * i.e. the candidates for a recognition change (hydrated, detach the ones left untouched),
     * the faces of the trashed assets included.
     *
     * @param string[]|null $ids only these faces (e.g. the similar ones found by FaceIndex)
     *
     * @return iterable<Attribute>
     */
    public function iterateMachineEmbeddings(string $definitionId, ?string $excludeAssetId = null, ?array $ids = null): iterable
    {
        if ([] === $ids) {
            return [];
        }

        return $this->createEmbeddingsQueryBuilder($definitionId, $excludeAssetId, $ids, withTrashed: true)
            ->select('a')
            ->andWhere('a.origin != :human')
            ->setParameter('human', Attribute::ORIGIN_HUMAN)
            ->getQuery()
            ->toIterable();
    }

    /**
     * The faces (values with an embedding) of an asset in the definition, in their order.
     *
     * @return Attribute[]
     */
    public function findEmbeddingsOfAsset(string $definitionId, string $assetId): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.definition = :def')
            ->andWhere('a.asset = :asset')
            ->andWhere('a.embedding IS NOT NULL')
            ->setParameter('def', $definitionId)
            ->setParameter('asset', $assetId)
            ->orderBy('a.position', 'ASC')
            ->addOrderBy('a.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The most confident detection of the value in the definition (the natural reference of a person).
     */
    public function findMostConfidentEmbedding(string $definitionId, string $value): ?Attribute
    {
        return $this->createEmbeddingsQueryBuilder($definitionId)
            ->select('a')
            ->andWhere('a.value = :value')
            ->setParameter('value', $value)
            ->orderBy('a.confidence', 'DESC')
            ->addOrderBy('a.createdAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The detections of the value in the definition, most confident first, as plain rows: the
     * faces of a person. Their assets are not checked here: the caller filters them in
     * Elasticsearch (AssetSearch), where the asset rights apply.
     *
     * @return list<array{id: string, asset: string}>
     */
    public function findEmbeddingsByConfidence(string $definitionId, string $value): array
    {
        $rows = $this->createEmbeddingsQueryBuilder($definitionId)
            ->select('a.id', 'IDENTITY(a.asset) AS assetId')
            ->andWhere('a.value = :value')
            ->setParameter('value', $value)
            ->orderBy('a.confidence', 'DESC')
            ->addOrderBy('a.createdAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'asset' => (string) $row['assetId'],
        ], $rows);
    }

    /**
     * The values of the definitions that are not referenced by any attribute value any more.
     *
     * @param string[] $definitionIds
     * @param string[] $values
     *
     * @return string[]
     */
    public function findUnusedValues(array $definitionIds, array $values): array
    {
        $values = array_values(array_unique($values));
        if (empty($values)) {
            return [];
        }
        if (empty($definitionIds)) {
            return $values;
        }

        $used = array_column($this->createQueryBuilder('a')
            ->select('DISTINCT a.value AS value')
            ->andWhere('a.definition IN (:defs)')
            ->andWhere('a.value IN (:values)')
            ->setParameter('defs', $definitionIds)
            ->setParameter('values', $values)
            ->getQuery()
            ->getArrayResult(), 'value');

        return array_values(array_diff($values, $used));
    }

    /**
     * Every face (attribute value carrying an embedding): the documents of the "face" index,
     * populated (and counted by PopulatePassListener) from this query.
     */
    public function getESQueryBuilder(string $alias = 't'): QueryBuilder
    {
        return $this
            ->createQueryBuilder($alias)
            ->andWhere($alias.'.embedding IS NOT NULL')
            ->addOrderBy($alias.'.id', 'ASC');
    }

    /**
     * @param string[]|null $ids
     * @param bool          $withTrashed the faces of the trashed assets too, which a reference or
     *                                   a photo of a person must not come from
     */
    private function createEmbeddingsQueryBuilder(string $definitionId, ?string $excludeAssetId = null, ?array $ids = null, bool $withTrashed = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.definition = :def')
            ->andWhere('a.embedding IS NOT NULL')
            ->setParameter('def', $definitionId)
            ->orderBy('a.createdAt', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->addOrderBy('a.id', 'ASC');

        if (!$withTrashed) {
            $qb
                ->innerJoin('a.asset', 'ast')
                ->andWhere('ast.deletedAt IS NULL');
        }

        if (null !== $excludeAssetId) {
            $qb
                ->andWhere('a.asset != :excludedAsset')
                ->setParameter('excludedAsset', $excludeAssetId);
        }
        if (null !== $ids) {
            $qb
                ->andWhere('a.id IN (:ids)')
                ->setParameter('ids', $ids);
        }

        return $qb;
    }

    public function deleteByAttributeEntity(string $entityId, string $workspaceId, string $entityListId): void
    {
        $expr = $this->getEntityManager()->getExpressionBuilder();
        $this
            ->createQueryBuilder('t')
            ->delete()
            ->andWhere($expr->in(
                't.id',
                $this
                    ->createQueryBuilder('a')
                    ->select('a.id')
                    ->innerJoin('a.definition', 'd')
                    ->andWhere('d.workspace = :w')
                    ->andWhere('d.type = :t')
                    ->andWhere('d.entityList = :etype')
                    ->andWhere('a.value = :id')
                    ->getDQL()
            ))
            ->setParameter('w', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName())
            ->setParameter('etype', $entityListId)
            ->setParameter('id', $entityId)
            ->getQuery()
            ->execute();
    }

    /**
     * IDs of the assets holding the entity in one of the definitions bound to its list.
     *
     * @return iterable<string>
     */
    public function iterateAssetIdsByAttributeEntity(string $workspaceId, string $entityListId, string $entityId): iterable
    {
        $qb = $this
            ->createQueryBuilder('a')
            ->select('DISTINCT IDENTITY(a.asset) AS assetId')
            ->innerJoin('a.definition', 'd')
            ->andWhere('d.workspace = :w')
            ->andWhere('d.type = :t')
            ->andWhere('d.entityList = :list')
            ->andWhere('a.value = :id')
            ->setParameter('w', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName())
            ->setParameter('list', $entityListId)
            ->setParameter('id', $entityId);

        foreach ($qb->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY) as $row) {
            yield (string) $row['assetId'];
        }
    }

    /**
     * Assets holding a value of the list (one of the given entities when given).
     *
     * @param string[]|null $entityIds
     *
     * @return iterable<string>
     */
    public function iterateAssetIdsByAttributeEntities(string $workspaceId, string $entityListId, ?array $entityIds): iterable
    {
        if (null !== $entityIds && empty($entityIds)) {
            return;
        }

        $qb = $this
            ->createQueryBuilder('a')
            ->select('DISTINCT IDENTITY(a.asset) AS assetId')
            ->innerJoin('a.definition', 'd')
            ->andWhere('d.workspace = :w')
            ->andWhere('d.type = :t')
            ->andWhere('d.entityList = :list')
            ->setParameter('w', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName())
            ->setParameter('list', $entityListId);
        if (null !== $entityIds) {
            $qb->andWhere('a.value IN (:ids)')->setParameter('ids', $entityIds);
        }

        foreach ($qb->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY) as $row) {
            yield (string) $row['assetId'];
        }
    }

    public function deleteByAttributeEntityList(string $entityListId, string $workspaceId): void
    {
        $expr = $this->getEntityManager()->getExpressionBuilder();
        $this
            ->createQueryBuilder('t')
            ->delete()
            ->andWhere($expr->in(
                't.id',
                $this
                    ->createQueryBuilder('a')
                    ->select('a.id')
                    ->innerJoin('a.definition', 'd')
                    ->andWhere('d.workspace = :w')
                    ->andWhere('d.type = :t')
                    ->andWhere('d.entityList = :listId')
                    ->getDQL()
            ))
            ->setParameter('w', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName())
            ->setParameter('listId', $entityListId)
            ->getQuery()
            ->execute();
    }

    /**
     * @param string[] $previousIds
     */
    public function replaceAttributeEntity(string $workspaceId, string $entityListId, string $newId, array $previousIds): void
    {
        $expr = $this->getEntityManager()->getExpressionBuilder();
        $this
            ->createQueryBuilder('t')
            ->update()
            ->set('t.value', ':newValue')
            ->andWhere($expr->in(
                't.id',
                $this
                    ->createQueryBuilder('a')
                    ->select('a.id')
                    ->innerJoin('a.definition', 'd')
                    ->andWhere('d.workspace = :w')
                    ->andWhere('d.type = :t')
                    ->andWhere('d.entityList = :etype')
                    ->andWhere('a.value IN (:prev)')
                    ->getDQL()
            ))
            ->setParameter('w', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName())
            ->setParameter('etype', $entityListId)
            ->setParameter('prev', $previousIds)
            ->setParameter('newValue', $newId)
            ->getQuery()
            ->execute();
    }
}
