<?php

declare(strict_types=1);

namespace App\Attribute;

use App\Attribute\Version\AttributeStateReader;
use App\Attribute\Version\AttributeVersionRecorder;
use App\Doctrine\Listener\AttributeVersionListener;
use App\Doctrine\Listener\AuditLogListener;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Workspace;
use App\Model\AuditLogActionEnum;
use App\Repository\Core\AssetRepository;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Logs and versions the attribute changes of a batch that writes through DQL/SQL, which the
 * UnitOfWork does not see: the values of the assets are read before and after the batch, one
 * AssetAttributeChanged entry is written per changed asset (which definitions changed, not
 * their values), and one AttributeVersion per changed attribute (see AttributeVersionRecorder).
 */
final readonly class AttributeChangeAuditor
{
    public function __construct(
        private EntityManagerInterface $em,
        private AuditLogManager $auditLogManager,
        private AttributeStateReader $stateReader,
        private AttributeVersionRecorder $versionRecorder,
    ) {
    }

    /**
     * @param string[]                                                                $assetIds   the assets of the workspace the batch may change
     * @param array<array{definitionId: ?string, action: ?string, assets: ?string[]}> $operations the actions of the batch
     * @param callable(): void                                                        $batch
     */
    public function audit(string $workspaceId, array $assetIds, array $operations, callable $batch): void
    {
        $workspace = AttributeVersionRecorder::$enabled ? $this->em->find(Workspace::class, $workspaceId) : null;
        $versioned = $workspace instanceof Workspace && $workspace->isAttributeHistoryEnabled();
        if ((!AuditLogManager::$enabled && !$versioned) || empty($assetIds)) {
            $batch();

            return;
        }

        $before = $this->stateReader->read($assetIds);

        $tracked = AuditLogListener::$trackAttributes;
        $versionTracked = AttributeVersionListener::$enabled;
        AuditLogListener::$trackAttributes = false;
        AttributeVersionListener::$enabled = false;
        try {
            $batch();
        } finally {
            AuditLogListener::$trackAttributes = $tracked;
            AttributeVersionListener::$enabled = $versionTracked;
        }

        $after = $this->stateReader->read($assetIds);

        $versions = $versioned
            ? $this->versionRecorder->record($before, $after, array_fill_keys($assetIds, $workspace))
            : 0;

        $changesByAsset = AuditLogManager::$enabled ? self::getChanges($assetIds, $operations, $before, $after) : [];
        if (empty($changesByAsset) && 0 === $versions) {
            return;
        }

        if (!empty($changesByAsset)) {
            $names = $this->getDefinitionNames(array_unique(array_merge(...array_map(
                static fn (array $changes): array => array_column($changes, 'definitionId'),
                array_values($changesByAsset),
            ))));
            /** @var AssetRepository $assetRepository */
            $assetRepository = $this->em->getRepository(Asset::class);
            $assets = $assetRepository->findByIds(array_keys($changesByAsset));
            foreach ($assets as $asset) {
                $changes = array_map(static function (array $change) use ($names): array {
                    $change['definitionName'] = $names[$change['definitionId']] ?? null;

                    return $change;
                }, $changesByAsset[$asset->getId()]);

                $this->auditLogManager->log(AuditLogActionEnum::AssetAttributeChanged, $asset, [
                    'changes' => $changes,
                ]);
            }
        }
        $this->em->flush();
    }

    /**
     * The changed definitions of each asset, with the action that changed them.
     *
     * @param string[]                                                                                                      $assetIds
     * @param array<array{definitionId: ?string, action: ?string, assets: ?string[]}>                                       $operations
     * @param array<string, array<string, array{definitionId: string, locale: ?string, items: list<array<string, mixed>>}>> $before
     * @param array<string, array<string, array{definitionId: string, locale: ?string, items: list<array<string, mixed>>}>> $after
     *
     * @return array<string, list<array{definitionId: string, definitionName: ?string, locale: ?string, op: string}>>
     */
    private static function getChanges(array $assetIds, array $operations, array $before, array $after): array
    {
        $changesByAsset = [];
        foreach ($assetIds as $assetId) {
            $old = $before[$assetId] ?? [];
            $new = $after[$assetId] ?? [];
            foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
                $oldValues = array_column($old[$key]['items'] ?? [], 'value');
                $newValues = array_column($new[$key]['items'] ?? [], 'value');
                sort($oldValues);
                sort($newValues);
                if ($oldValues === $newValues) {
                    continue;
                }

                $entry = $old[$key] ?? $new[$key];
                $definitionId = $entry['definitionId'];
                $changesByAsset[$assetId][] = [
                    'definitionId' => $definitionId,
                    'definitionName' => null,
                    'locale' => $entry['locale'],
                    'op' => empty($newValues) ? BatchAttributeManager::ACTION_DELETE : self::getOperation($operations, $assetId, $definitionId),
                ];
            }
        }

        return $changesByAsset;
    }

    /**
     * The action that changed the values of a definition of an asset ("set" when several did).
     *
     * @param array<array{definitionId: ?string, action: ?string, assets: ?string[]}> $operations
     */
    private static function getOperation(array $operations, string $assetId, string $definitionId): string
    {
        $actions = [];
        foreach ($operations as $operation) {
            if ((null === $operation['definitionId'] || $operation['definitionId'] === $definitionId)
                && (null === $operation['assets'] || in_array($assetId, $operation['assets'], true))) {
                $actions[$operation['action'] ?? BatchAttributeManager::ACTION_SET] = true;
            }
        }

        return 1 === count($actions) ? array_key_first($actions) : BatchAttributeManager::ACTION_SET;
    }

    /**
     * @param string[] $definitionIds
     *
     * @return array<string, string>
     */
    private function getDefinitionNames(array $definitionIds): array
    {
        if (empty($definitionIds)) {
            return [];
        }

        $names = [];
        foreach ($this->em->getRepository(AttributeDefinition::class)->findBy(['id' => $definitionIds]) as $definition) {
            $names[$definition->getId()] = $definition->getName();
        }

        return $names;
    }
}
