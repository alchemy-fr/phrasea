<?php

declare(strict_types=1);

namespace App\Attribute\Version;

use App\Entity\Core\Attribute;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The values of assets (a suggestion is not one), read without hydrating any entity.
 *
 * An item holds the attribute ID (to compute changes, never stored in a version) and the
 * fields needed to recreate the value: value, position, origin, originVendor,
 * originVendorContext, originUserId, confidence, locked, annotations.
 */
final readonly class AttributeStateReader
{
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public static function key(string $definitionId, ?string $locale): string
    {
        return $definitionId.'|'.($locale ?? '');
    }

    /**
     * @param string[]      $assetIds
     * @param string[]|null $definitionIds
     *
     * @return array<string, array<string, array{definitionId: string, locale: ?string, items: list<array<string, mixed>>}>> asset ID => definition|locale => values
     */
    public function read(array $assetIds, ?array $definitionIds = null): array
    {
        if (empty($assetIds) || (null !== $definitionIds && empty($definitionIds))) {
            return [];
        }

        $state = [];
        foreach (array_chunk(array_values(array_unique($assetIds)), self::CHUNK) as $chunk) {
            $queryBuilder = $this->em->createQueryBuilder()
                ->select(
                    'a.id AS id',
                    'IDENTITY(a.asset) AS assetId',
                    'IDENTITY(a.definition) AS definitionId',
                    'a.locale AS locale',
                    'a.value AS value',
                    'a.position AS position',
                    'a.origin AS origin',
                    'a.originVendor AS originVendor',
                    'a.originVendorContext AS originVendorContext',
                    'a.originUserId AS originUserId',
                    'a.confidence AS confidence',
                    'a.locked AS locked',
                    'a.assetAnnotations AS annotations',
                )
                ->from(Attribute::class, 'a')
                ->andWhere('a.asset IN (:ids)')
                ->andWhere('a.status = :status')
                ->setParameter('ids', $chunk)
                ->setParameter('status', Attribute::STATUS_VALID);
            if (null !== $definitionIds) {
                $queryBuilder
                    ->andWhere('a.definition IN (:definitions)')
                    ->setParameter('definitions', array_values(array_unique($definitionIds)));
            }

            foreach ($queryBuilder->getQuery()->getScalarResult() as $row) {
                $locale = null !== $row['locale'] && '' !== $row['locale'] ? (string) $row['locale'] : null;
                $definitionId = (string) $row['definitionId'];
                $key = self::key($definitionId, $locale);
                $state[(string) $row['assetId']][$key]['definitionId'] = $definitionId;
                $state[(string) $row['assetId']][$key]['locale'] = $locale;
                $state[(string) $row['assetId']][$key]['items'][] = self::normalizeItem([
                    ...$row,
                    'annotations' => \is_string($row['annotations']) ? json_decode($row['annotations'], true) : $row['annotations'],
                ]);
            }
        }

        foreach ($state as &$keys) {
            foreach ($keys as &$entry) {
                $entry['items'] = AttributeHistoryReplayer::sort($entry['items']);
            }
        }

        return $state;
    }

    /**
     * The item of an attribute entity, as read() gives it.
     *
     * @return array<string, mixed>
     */
    public static function createItem(Attribute $attribute): array
    {
        return self::normalizeItem([
            'id' => $attribute->getId(),
            'value' => $attribute->getValue(),
            'position' => $attribute->getPosition(),
            'origin' => $attribute->hasOrigin() ? $attribute->getOrigin() : Attribute::ORIGIN_MACHINE,
            'originVendor' => $attribute->getOriginVendor(),
            'originVendorContext' => $attribute->getOriginVendorContext(),
            'originUserId' => $attribute->getOriginUserId(),
            'confidence' => $attribute->getConfidence(),
            'locked' => $attribute->isLocked(),
            'annotations' => $attribute->getAssetAnnotations(),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function normalizeItem(array $row): array
    {
        $originUserId = $row['originUserId'] ?? null;

        return [
            'id' => isset($row['id']) ? (string) $row['id'] : null,
            'value' => (string) $row['value'],
            'position' => (int) ($row['position'] ?? 0),
            'origin' => (int) ($row['origin'] ?? Attribute::ORIGIN_MACHINE),
            'originVendor' => $row['originVendor'] ?? null,
            'originVendorContext' => $row['originVendorContext'] ?? null,
            'originUserId' => null !== $originUserId ? (string) $originUserId : null,
            'confidence' => (float) ($row['confidence'] ?? 1.0),
            'locked' => (bool) ($row['locked'] ?? false),
            'annotations' => !empty($row['annotations']) ? $row['annotations'] : null,
        ];
    }
}
