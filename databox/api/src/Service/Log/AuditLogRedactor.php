<?php

declare(strict_types=1);

namespace App\Service\Log;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Attribute\Version\AttributeVersionAccess;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Log\AuditLog;
use App\Model\AuditLogActionEnum;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Leaves out of the "data" of the audit log entries what a user who is not an admin may not see.
 *
 * Each action lists what it shows, the rest is dropped: the data of an action unknown here is empty.
 */
final class AuditLogRedactor
{
    use SecurityAwareTrait;

    /**
     * Stands for the values of a changed field which are left out.
     */
    final public const array REDACTED_VALUES = ['redacted' => true];

    /**
     * The actions naming collections, with the keys of "data" holding their IDs.
     */
    private const array COLLECTION_KEYS = [
        AuditLogActionEnum::AssetMoved->value => ['oldCollectionId', 'newCollectionId'],
        AuditLogActionEnum::AssetAddedToCollection->value => ['collectionId'],
        AuditLogActionEnum::AssetRemovedFromCollection->value => ['collectionId'],
    ];

    /**
     * The fields of an updated object whose values are shown.
     */
    private const array SAFE_FIELDS = ['privacy', 'status', 'name', 'enabled', 'startsAt', 'expiresAt'];

    private const array ATTRIBUTE_CHANGE_KEYS = ['definitionId', 'definitionName', 'locale', 'op'];
    private const array SUGGESTION_KEYS = ['attributeId', 'definitionId', 'definitionName', 'locale', 'originVendor'];

    private const int COLLECTIONS_BATCH_SIZE = 500;

    /**
     * The visible attribute definitions by asset ID, for each security token.
     *
     * @var \WeakMap<object, array<string, string[]>>
     */
    private \WeakMap $definitionIds;

    /**
     * Whether each collection is readable, by collection ID, for each security token.
     *
     * @var \WeakMap<object, array<string, bool>>
     */
    private \WeakMap $readableCollections;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeVersionAccess $attributeVersionAccess,
    ) {
        $this->definitionIds = new \WeakMap();
        $this->readableCollections = new \WeakMap();
    }

    /**
     * @return AuditLogActionEnum[] the actions whose data names collections
     */
    public static function getCollectionActions(): array
    {
        return array_map(AuditLogActionEnum::from(...), array_keys(self::COLLECTION_KEYS));
    }

    /**
     * What the current user may see of the entries of an asset.
     *
     * @param iterable<array<string, mixed>> $collectionData the data of the entries naming collections (see getCollectionActions())
     */
    public function resolveAssetVisibility(Asset $asset, iterable $collectionData): AuditLogVisibility
    {
        if ($this->isAdmin()) {
            return new AuditLogVisibility(true);
        }

        $collectionIds = [];
        foreach ($collectionData as $data) {
            foreach (self::getCollectionIds($data, array_unique(array_merge(...array_values(self::COLLECTION_KEYS)))) as $id) {
                $collectionIds[$id] = $id;
            }
        }

        return new AuditLogVisibility(
            false,
            [$asset->getId() => $this->getVisibleDefinitionIds($asset)],
            $this->filterReadableCollections(array_values($collectionIds)),
        );
    }

    /**
     * What the current user may see of a single entry.
     */
    public function resolveVisibility(AuditLog $log): AuditLogVisibility
    {
        if ($this->isAdmin()) {
            return new AuditLogVisibility(true);
        }

        $definitionIds = [];
        if (in_array($log->getAction(), [
            AuditLogActionEnum::AssetAttributeChanged,
            AuditLogActionEnum::AttributeSuggestionAccepted,
            AuditLogActionEnum::AttributeSuggestionDeclined,
        ], true) && null !== $log->getObjectId()) {
            $asset = $this->em->find(Asset::class, $log->getObjectId());
            if ($asset instanceof Asset) {
                $definitionIds[$asset->getId()] = $this->getVisibleDefinitionIds($asset);
            }
        }

        return new AuditLogVisibility(false, $definitionIds, $this->filterReadableCollections(self::getLogCollectionIds($log)));
    }

    /**
     * Checks at once the collections named by a list of entries about to be mapped, instead of one entry after the other.
     *
     * @param iterable<AuditLog> $logs
     */
    public function preloadCollections(iterable $logs): void
    {
        if ($this->isAdmin()) {
            return;
        }

        $collectionIds = [];
        foreach ($logs as $log) {
            array_push($collectionIds, ...self::getLogCollectionIds($log));
        }
        $this->filterReadableCollections($collectionIds);
    }

    /**
     * @return string[]
     */
    private static function getLogCollectionIds(AuditLog $log): array
    {
        return self::getCollectionIds($log->getData(), self::COLLECTION_KEYS[$log->getAction()->value] ?? []);
    }

    /**
     * @param array<string, mixed> $data
     * @param string[]             $keys
     *
     * @return string[]
     */
    private static function getCollectionIds(array $data, array $keys): array
    {
        return array_values(array_filter(self::pick($data, $keys), is_string(...)));
    }

    /**
     * @return array<string, mixed>
     */
    public function redactData(AuditLog $log, AuditLogVisibility $visibility): array
    {
        $data = $log->getData();
        if ($visibility->full) {
            return $data;
        }

        return match ($log->getAction()) {
            AuditLogActionEnum::AssetAttributeChanged => [
                'changes' => self::filterByDefinition($data['changes'] ?? null, self::ATTRIBUTE_CHANGE_KEYS, $log, $visibility),
            ],
            AuditLogActionEnum::AttributeSuggestionAccepted,
            AuditLogActionEnum::AttributeSuggestionDeclined => [
                'suggestions' => self::filterByDefinition($data['suggestions'] ?? null, self::SUGGESTION_KEYS, $log, $visibility),
            ],
            AuditLogActionEnum::AssetMoved => array_filter(
                self::pick($data, self::COLLECTION_KEYS[AuditLogActionEnum::AssetMoved->value]),
                static fn (mixed $id): bool => null === $id || $visibility->isCollectionReadable($id),
            ),
            AuditLogActionEnum::AssetAddedToCollection,
            AuditLogActionEnum::AssetRemovedFromCollection => $visibility->isCollectionReadable($data['collectionId'] ?? null)
                ? self::pick($data, ['collectionId', 'collectionTitle'])
                : [],
            AuditLogActionEnum::AssetDownloaded => self::pick($data, ['renditions', 'renditionNames', 'fileVersion', 'shareId']),
            AuditLogActionEnum::PermissionGranted,
            AuditLogActionEnum::PermissionChanged,
            AuditLogActionEnum::PermissionRevoked => $data,
            AuditLogActionEnum::ObjectUpdated => self::redactChanges($data),
            default => [],
        };
    }

    /**
     * @param string[] $keys what is kept of each item
     *
     * @return list<array<string, mixed>>
     */
    private static function filterByDefinition(mixed $items, array $keys, AuditLog $log, AuditLogVisibility $visibility): array
    {
        $kept = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && $visibility->isDefinitionVisible($log->getObjectId(), $item['definitionId'] ?? null)) {
                $kept[] = self::pick($item, $keys);
            }
        }

        return $kept;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function redactChanges(array $data): array
    {
        if (!is_array($data['changes'] ?? null)) {
            return [];
        }

        $changes = [];
        foreach ($data['changes'] as $field => $change) {
            $changes[$field] = in_array($field, self::SAFE_FIELDS, true) ? $change : self::REDACTED_VALUES;
        }

        return ['changes' => $changes];
    }

    /**
     * @param array<string, mixed> $data
     * @param string[]             $keys
     *
     * @return array<string, mixed>
     */
    private static function pick(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }

    /**
     * @return string[]
     */
    private function getVisibleDefinitionIds(Asset $asset): array
    {
        $token = $this->security->getToken();
        if (null === $token) {
            return [];
        }

        $byAsset = $this->definitionIds[$token] ?? [];
        if (!isset($byAsset[$asset->getId()])) {
            $byAsset[$asset->getId()] = $this->attributeVersionAccess->getVisibleDefinitionIds($asset);
            $this->definitionIds[$token] = $byAsset;
        }

        return $byAsset[$asset->getId()];
    }

    /**
     * @param string[] $collectionIds
     *
     * @return string[] the collections which still exist and are readable
     */
    private function filterReadableCollections(array $collectionIds): array
    {
        $token = $this->security->getToken();
        if (null === $token) {
            return [];
        }

        $collectionIds = array_values(array_unique($collectionIds));
        $readable = $this->readableCollections[$token] ?? [];
        $unknownIds = array_values(array_filter(
            $collectionIds,
            static fn (string $id): bool => !isset($readable[$id]) && Uuid::isValid($id),
        ));
        foreach (array_chunk($unknownIds, self::COLLECTIONS_BATCH_SIZE) as $ids) {
            $readable += array_fill_keys($ids, false);
            foreach ($this->em->getRepository(Collection::class)->findBy(['id' => $ids]) as $collection) {
                $readable[$collection->getId()] = $this->isGranted(AbstractVoter::READ, $collection);
            }
        }
        $this->readableCollections[$token] = $readable;

        return array_values(array_filter($collectionIds, static fn (string $id): bool => $readable[$id] ?? false));
    }
}
