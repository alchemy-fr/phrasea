<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Api\Traits\UserLocaleTrait;
use App\Attribute\Type\CollectionPathAttributeType;
use App\Elasticsearch\AQL\AQLToESQuery;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAsset;
use App\Repository\Core\CollectionRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Nonstandard\Uuid;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Base class for built-in attributes filtering assets on the collections they belong to.
 *
 * The underlying ES field holds the absolute path of each collection the asset is
 * directly attached to. Sub classes decide which sub field is queried, and therefore
 * whether the descendant collections are included or not.
 */
abstract class AbstractCollectionBuiltInAttribute extends AbstractBuiltInAttribute
{
    use UserLocaleTrait;

    /**
     * Indexed paths are made of collection UUIDs: this one matches no asset.
     */
    private const string NO_COLLECTION_PATH = '/none';

    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly Security $security,
    ) {
    }

    #[\Override]
    public function getType(): string
    {
        return CollectionPathAttributeType::getName();
    }

    private static function extractIdFromPath(string $path): string
    {
        $parts = explode('/', $path);

        return array_last($parts);
    }

    /**
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>|null>
     */
    #[\Override]
    public function normalizeBuckets(array $buckets): array
    {
        $ids = array_map(fn (array $bucket): string => self::extractIdFromPath($bucket['key']), $buckets);

        /** @var Collection[] $collections */
        $collections = DoctrineUtil::getIndexFromIds($this->em->getRepository(Collection::class), $ids);

        return array_map(function (array $bucket) use ($collections): ?array {
            $id = self::extractIdFromPath($bucket['key']);

            $collection = $collections[$id] ?? null;
            if (null === $collection) {
                return null;
            }
            $preferredLocales = $this->getPreferredLocales($collection->getWorkspace());
            $levels = [];
            $parentId = null;
            $pColl = $collection;
            while ($pColl) {
                if (!$this->security->isGranted(AbstractVoter::READ, $pColl)) {
                    break;
                }
                if (1 === count($levels)) {
                    $parentId = $pColl->getId();
                }

                $levels[] = $pColl->getTranslatedField(Collection::TR_FIELD_NAME, $preferredLocales, $pColl->getName()) ?? $pColl->getId();
                $pColl = $pColl->getParent();
            }

            if (empty($levels)) {
                return null;
            }

            $bucket['key'] = [
                'value' => $collection->getId(),
                'label' => implode(' / ', array_reverse($levels)),
                'item' => [
                    'id' => $collection->getId(),
                    'name' => $levels[0],
                    // Nests the buckets: null as well when the parent is not readable
                    'parentId' => $parentId,
                ],
            ];

            return $bucket;
        }, $buckets);
    }

    /**
     * @param CollectionAsset $item
     */
    #[\Override]
    protected function resolveCollectionItem(mixed $item): Collection
    {
        return $item->getCollection();
    }

    /**
     * @param Collection $value
     */
    #[\Override]
    public function resolveLabel(mixed $value): string
    {
        return $value->getName();
    }

    /**
     * @param Collection $value
     */
    #[\Override]
    protected function resolveKey(mixed $value): string
    {
        return $value->getId();
    }

    public function getValueFromAsset(Asset $asset): mixed
    {
        return $asset->getCollections()->filter(fn (CollectionAsset $collectionAsset) => !$collectionAsset->getCollection()->isStory()
            && $this->security->isGranted(AbstractVoter::READ, $collectionAsset->getCollection())
        );
    }

    #[\Override]
    public function isMultiple(): bool
    {
        return true;
    }

    protected function resolveItem(mixed $value)
    {
        return $value;
    }

    protected function getAggregationTranslationKey(): string
    {
        return 'collections';
    }

    /**
     * @param array<string, mixed> $options
     */
    #[\Override]
    public function normalizeValueForSearch(mixed $value, array $options = []): mixed
    {
        return $this->normalizeValuesForSearch([$value], $options)[0];
    }

    /**
     * @param array<mixed>         $values
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    #[\Override]
    public function normalizeValuesForSearch(array $values, array $options = []): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (!$value || !is_string($value)) {
                continue;
            }
            if (!Uuid::isValid($value)) {
                throw new NotFoundHttpException('Invalid collection ID');
            }
            $ids[] = $value;
        }

        /** @var CollectionRepository $repository */
        $repository = $this->em->getRepository(Collection::class);
        $collections = $repository->findByIdsWithAncestors($ids);

        return array_map(function (mixed $value) use ($collections, $options): ?string {
            if (!$value || !is_string($value)) {
                return null;
            }

            return $this->resolveCollectionPath($collections[strtolower($value)] ?? null, $options);
        }, $values);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveCollectionPath(?Collection $collection, array $options): string
    {
        // Attribute filter rules are written by an administrator and apply whatever the collections their
        // users can read; one naming an unknown collection cannot be applied and hides the workspace.
        if (true === ($options[AQLToESQuery::OPT_TRUSTED_CONDITIONS] ?? false)) {
            if (!$collection) {
                throw new NotFoundHttpException('Collection not found');
            }

            return $collection->getAbsolutePath();
        }

        // In a search, an unknown collection matches no asset, and so does one the user cannot read:
        // it would otherwise reveal which of the readable assets belong to it.
        if (!$collection || !$this->security->isGranted(AbstractVoter::READ, $collection)) {
            return self::NO_COLLECTION_PATH;
        }

        return $collection->getAbsolutePath();
    }
}
