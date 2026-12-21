<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use App\Attribute\Version\AttributeStateReader;
use App\Attribute\Version\AttributeVersionRecorder;
use App\Entity\Core\Attribute;
use App\Entity\Core\Workspace;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;

/**
 * Versions the attribute changes the UnitOfWork sees (see AttributeVersionRecorder): the values of
 * the changed attributes are read from the database (the state before the flush), then the
 * scheduled insertions, updates and deletions are applied to them to get the state after it.
 *
 * Runs after the onFlush listeners that change attributes, before the audit log one.
 */
#[AsDoctrineListener(Events::onFlush, priority: -90)]
final class AttributeVersionListener
{
    /**
     * Turned off by the writers that version the attribute changes themselves (AttributeChangeAuditor).
     */
    public static bool $enabled = true;

    public function __construct(
        private readonly AttributeStateReader $stateReader,
        private readonly AttributeVersionRecorder $recorder,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!self::$enabled || !AttributeVersionRecorder::$enabled) {
            return;
        }

        $uow = $args->getObjectManager()->getUnitOfWork();

        /** @var array<string, Attribute> $written the inserted or updated attributes, by ID */
        $written = [];
        /** @var array<string, true> $replaced the IDs of the rows whose stored value no longer holds */
        $replaced = [];
        /** @var array<string, array<string, true>> $keys the changed attributes: asset ID => definition|locale */
        $keys = [];
        /** @var array<string, Workspace|null> $workspaces */
        $workspaces = [];
        /** @var array<string, true> $newAssets */
        $newAssets = [];

        $track = function (Attribute $attribute, ?string $locale) use ($uow, &$keys, &$workspaces, &$newAssets): ?string {
            $asset = $attribute->getAsset();
            $definition = $attribute->getDefinition();
            if (null === $asset || null === $definition
                || $uow->isScheduledForDelete($asset) || $uow->isScheduledForDelete($definition)) {
                return null;
            }

            $assetId = $asset->getId();
            $keys[$assetId][AttributeStateReader::key($definition->getId(), $locale)] = true;
            $workspaces[$assetId] ??= $asset->getWorkspace();
            if ($uow->isScheduledForInsert($asset)) {
                $newAssets[$assetId] = true;
            }

            return $assetId;
        };

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Attribute && null !== $track($entity, $entity->getLocale())) {
                $written[$entity->getId()] = $entity;
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Attribute) {
                continue;
            }
            $changeSet = $uow->getEntityChangeSet($entity);
            if (!isset($changeSet['value']) && !isset($changeSet['locale']) && !isset($changeSet['status'])) {
                continue;
            }
            if (isset($changeSet['locale'])) {
                $track($entity, $changeSet['locale'][0]);
            }
            if (null !== $track($entity, $entity->getLocale())) {
                $written[$entity->getId()] = $entity;
                $replaced[$entity->getId()] = true;
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Attribute) {
                $locale = self::getOriginalLocale($uow, $entity);
                if (null !== $track($entity, $locale)) {
                    $replaced[$entity->getId()] = true;
                }
            }
        }

        if (empty($keys)) {
            return;
        }

        $definitionIds = [];
        foreach ($keys as $assetKeys) {
            foreach (array_keys($assetKeys) as $key) {
                $definitionIds[explode('|', $key, 2)[0]] = true;
            }
        }

        $stored = $this->stateReader->read(array_keys(array_diff_key($keys, $newAssets)), array_keys($definitionIds));
        $before = [];
        $after = [];
        foreach ($keys as $assetId => $assetKeys) {
            foreach (array_keys($assetKeys) as $key) {
                $entry = $stored[$assetId][$key] ?? null;
                if (null !== $entry) {
                    $before[$assetId][$key] = $entry;
                    $after[$assetId][$key] = [
                        ...$entry,
                        'items' => array_values(array_filter($entry['items'], static fn (array $item): bool => !isset($replaced[$item['id']]))),
                    ];
                }
            }
        }

        foreach ($written as $attribute) {
            if (Attribute::STATUS_VALID !== $attribute->getStatus()) {
                continue;
            }
            $assetId = $attribute->getAsset()->getId();
            $definitionId = $attribute->getDefinition()->getId();
            $locale = $attribute->getLocale();
            $key = AttributeStateReader::key($definitionId, $locale);
            $after[$assetId][$key]['definitionId'] = $definitionId;
            $after[$assetId][$key]['locale'] = null !== $locale && '' !== $locale ? $locale : null;
            $after[$assetId][$key]['items'][] = AttributeStateReader::createItem($attribute);
        }

        $this->recorder->record($before, $after, $workspaces, true);
    }

    private static function getOriginalLocale(UnitOfWork $uow, Attribute $attribute): ?string
    {
        $original = $uow->getOriginalEntityData($attribute);

        return array_key_exists('locale', $original) ? $original['locale'] : $attribute->getLocale();
    }
}
