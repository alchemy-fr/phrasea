<?php

declare(strict_types=1);

namespace App\Attribute;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;

/**
 * Replays in memory the actions of a batch update on the values of multiple attributes, exactly as
 * {@see BatchAttributeManager::handleBatch()} writes them, to know the values each asset would end with.
 *
 * An action handleBatch() would refuse is left out: its error is reported there.
 *
 * @phpstan-type EntryRow array{id: ?string, locale: ?string, value: ?string, origin: ?int, originVendor: ?string, originVendorContext: ?string, status: int}
 * @phpstan-type EntryRows array<string, array<string, list<EntryRow>>>
 */
final readonly class BatchEntriesSimulator
{
    public function __construct(
        private AttributeTypeRegistry $typeRegistry,
    ) {
    }

    /**
     * @param EntryRows                                                        $rows            the values by asset ID, then by definition ID
     * @param iterable<array{0: AttributeActionInput, 1: AttributeDefinition}> $actions         the actions in their order, each with the definition it writes
     * @param array<string, Asset>                                             $assets          the assets of the batch, by ID
     * @param string[]                                                         $defaultAssetIds the assets of the actions that name none
     *
     * @return array{0: EntryRows, 1: array<string, array<string, true>>} the resulting values, and the definitions touched by asset ID
     */
    public function simulate(array $rows, iterable $actions, array $assets, array $defaultAssetIds): array
    {
        $touched = [];

        foreach ($actions as [$action, $definition]) {
            if (!$definition->isMultiple()) {
                continue;
            }

            $definitionId = $definition->getId();
            $assetIds = $action->assets ?? $defaultAssetIds;
            $status = null !== $action->status && '' !== $action->status
                ? AttributeAssigner::getStatus((string) $action->status)
                : Attribute::STATUS_VALID;

            switch ($action->action) {
                case BatchAttributeManager::ACTION_ADD:
                    $dbValue = \is_scalar($action->value) ? $this->toDbValue($definition, $action->value) : null;
                    if (null === $dbValue) {
                        break;
                    }

                    $locale = $action->locale ? LocaleUtil::normalizeLocale($action->locale) : null;
                    foreach ($assetIds as $assetId) {
                        $touched[$assetId][$definitionId] = true;
                        foreach ($rows[$assetId][$definitionId] ?? [] as $row) {
                            if ($row['value'] === $dbValue && $row['status'] === $status && $row['locale'] === $locale) {
                                continue 2;
                            }
                        }
                        if (self::isTargeted($assets, $assetId, $definition)) {
                            $rows[$assetId][$definitionId][] = self::createRow($action, $definition, $dbValue, $status);
                        }
                    }
                    break;
                case BatchAttributeManager::ACTION_DELETE:
                    $values = null !== $action->value ? $this->toDbValues($definition, $action->value) : null;
                    $origin = $action->origin ? array_search($action->origin, Attribute::ORIGIN_LABELS, true) : null;
                    if ([] === $values || false === $origin) {
                        break;
                    }
                    // The attributes given by ID are deleted whatever their status
                    $deletedStatus = $action->id || $action->ids ? null : $status;

                    foreach ($assetIds as $assetId) {
                        $touched[$assetId][$definitionId] = true;
                        $rows[$assetId][$definitionId] = array_values(array_filter(
                            $rows[$assetId][$definitionId] ?? [],
                            static fn (array $row): bool => !(
                                (!$action->id || $row['id'] === $action->id)
                                && (!$action->ids || \in_array($row['id'], $action->ids, true))
                                && (null === $values || \in_array($row['value'], $values, true))
                                && (null === $origin || $row['origin'] === $origin)
                                && (!$action->originVendor || $row['originVendor'] === $action->originVendor)
                                && (!$action->originVendorContext || $row['originVendorContext'] === $action->originVendorContext)
                                && (null === $deletedStatus || $row['status'] === $deletedStatus)
                            ),
                        ));
                    }
                    break;
                case BatchAttributeManager::ACTION_SET:
                    if ($action->id) {
                        $this->setOne($rows, $touched, $action, $definition, $assets, $assetIds);
                        break;
                    }
                    if (!\is_array($action->value)) {
                        break;
                    }

                    foreach ($assetIds as $assetId) {
                        $touched[$assetId][$definitionId] = true;
                        // Every locale of the status is replaced
                        $rows[$assetId][$definitionId] = array_values(array_filter(
                            $rows[$assetId][$definitionId] ?? [],
                            static fn (array $row): bool => $row['status'] !== $status,
                        ));
                        if (!self::isTargeted($assets, $assetId, $definition)) {
                            continue;
                        }
                        foreach ($action->value as $value) {
                            $dbValue = $this->toDbValue($definition, $value);
                            if (null !== $dbValue) {
                                $rows[$assetId][$definitionId][] = self::createRow($action, $definition, $dbValue, $status);
                            }
                        }
                    }
                    break;
            }
        }

        return [$rows, $touched];
    }

    /**
     * The number of values of the asset (the suggestions are none), by locale ("" without locale).
     *
     * @param list<EntryRow> $rows
     *
     * @return array<string, int>
     */
    public static function countByLocale(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            if (Attribute::STATUS_VALID === $row['status']) {
                $locale = AttributeInterface::NO_LOCALE === $row['locale'] ? '' : (string) $row['locale'];
                $counts[$locale] = ($counts[$locale] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * A "set" on an attribute given by its ID: its value changes, or it is removed by an empty one.
     *
     * @param EntryRows                          $rows
     * @param array<string, array<string, true>> $touched
     * @param array<string, Asset>               $assets
     * @param string[]                           $assetIds
     */
    private function setOne(array &$rows, array &$touched, AttributeActionInput $action, AttributeDefinition $definition, array $assets, array $assetIds): void
    {
        $definitionId = $definition->getId();
        $hasTarget = false;
        foreach ($assetIds as $assetId) {
            $hasTarget = $hasTarget || self::isTargeted($assets, $assetId, $definition);
        }
        if (!$hasTarget) {
            return;
        }

        foreach ($assetIds as $assetId) {
            foreach ($rows[$assetId][$definitionId] ?? [] as $i => $row) {
                if ($row['id'] !== $action->id) {
                    continue;
                }

                $touched[$assetId][$definitionId] = true;
                $dbValue = $this->toDbValue($definition, $action->value);
                if (null === $dbValue) {
                    array_splice($rows[$assetId][$definitionId], $i, 1);

                    return;
                }

                $origin = $action->origin ? array_search($action->origin, Attribute::ORIGIN_LABELS, true) : false;
                $row['origin'] = false !== $origin ? $origin : ($row['origin'] ?? Attribute::ORIGIN_MACHINE);
                if ($action->status) {
                    $row['status'] = AttributeAssigner::getStatus((string) $action->status);
                } elseif (Attribute::ORIGIN_HUMAN === $row['origin']) {
                    $row['status'] = Attribute::STATUS_VALID;
                }
                if ($action->locale) {
                    $row['locale'] = $definition->isTranslatable() ? LocaleUtil::normalizeLocale($action->locale) : null;
                }
                $row['value'] = $dbValue;
                $rows[$assetId][$definitionId][$i] = $row;

                return;
            }
        }
    }

    /**
     * @return EntryRow
     */
    private static function createRow(AttributeActionInput $action, AttributeDefinition $definition, string $dbValue, int $status): array
    {
        $origin = $action->origin ? array_search($action->origin, Attribute::ORIGIN_LABELS, true) : false;

        return [
            'id' => null,
            'locale' => $action->locale && $definition->isTranslatable() ? LocaleUtil::normalizeLocale($action->locale) : null,
            'value' => $dbValue,
            'origin' => false !== $origin ? $origin : Attribute::ORIGIN_MACHINE,
            'originVendor' => $action->originVendor,
            'originVendorContext' => $action->originVendorContext,
            'status' => $status,
        ];
    }

    /**
     * @param array<string, Asset> $assets
     */
    private static function isTargeted(array $assets, string $assetId, AttributeDefinition $definition): bool
    {
        $asset = $assets[$assetId] ?? null;

        return null !== $asset
            && $asset->getWorkspaceId() === $definition->getWorkspaceId()
            && $definition->isTargetedForAsset($asset);
    }

    private function toDbValue(AttributeDefinition $definition, mixed $value): ?string
    {
        $type = $this->typeRegistry->getStrictType((string) $definition->getType());
        $normalized = $type->normalizeValue($value);

        return null !== $normalized ? $type->convertToDbValue($normalized) : null;
    }

    /**
     * @return string[]
     */
    private function toDbValues(AttributeDefinition $definition, mixed $value): array
    {
        $values = [];
        foreach (\is_array($value) ? $value : [$value] as $v) {
            $dbValue = $this->toDbValue($definition, $v);
            if (null !== $dbValue) {
                $values[] = $dbValue;
            }
        }

        return array_values(array_unique($values));
    }
}
