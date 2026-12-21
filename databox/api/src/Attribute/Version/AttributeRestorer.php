<?php

declare(strict_types=1);

namespace App\Attribute\Version;

use Alchemy\AuthBundle\Security\JwtInterface;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Api\Model\Input\Attribute\AttributeVersionRestoreInput;
use App\Api\Model\Input\InputLimits;
use App\Attribute\BatchAttributeManager;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeVersion;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AssetVoter;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Restores previous attribute values (see AttributeVersionRestoreInput for the three modes).
 *
 * The target state of each attribute (asset, definition, locale) is rebuilt by rewinding its
 * versions from its current state; the difference is then written through
 * BatchAttributeManager::handleBatch(), which logs and versions it in turn: a restoration can be
 * undone as well.
 *
 * Undoing changes conflicts with the changes made since on the same attribute: those attributes
 * are left out, unless "overwrite" is given (the later changes are then undone as well).
 * An attribute whose text patches no longer apply (written outside of the history) is never restored.
 */
final readonly class AttributeRestorer
{
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private AttributeStateReader $stateReader,
        private AttributeHistoryReplayer $replayer,
        private AttributeVersionAccess $access,
        private AssetAttributeFilterChecker $attributeFilterChecker,
        private AssetPolicyManager $assetPolicyManager,
        private BatchAttributeManager $batchAttributeManager,
    ) {
    }

    /**
     * @return array{assets: int, changes: int, conflicts: int, notEditable: int, unchanged: int, unavailable: int, next: ?string, truncated: bool}
     */
    public function restore(AttributeVersionRestoreInput $input, ?JwtInterface $userOrClient): array
    {
        $result = [
            'assets' => 0,
            'changes' => 0,
            'conflicts' => 0,
            'notEditable' => 0,
            'unchanged' => 0,
            'unavailable' => 0,
            'next' => null,
            'truncated' => false,
        ];

        if (null !== $input->date) {
            [$assets, $targets, $result['truncated']] = $this->getDateTargets($input->date, $input->assets ?? [], $input->definitionIds);
        } else {
            if (null !== $input->operationId) {
                [$undone, $result['next']] = $this->getOperationVersions($input->operationId, $input->cursor);
            } else {
                $undone = $this->getVersions($input->versionIds ?? []);
            }

            $assets = $this->getEditableAssets(array_unique(array_column($undone, 'assetId')));
            $undone = array_values(array_filter($undone, static fn (array $version): bool => isset($assets[$version['assetId']])));
            if (null !== $input->versionIds && empty($undone)) {
                throw new NotFoundHttpException('Attribute versions not found');
            }

            $targets = $this->getUndoTargets($undone);
        }

        $changes = $this->computeChanges($assets, $targets, $input->overwrite, $result);
        if (!$input->dryRun) {
            $this->apply($assets, $changes, $userOrClient);
        }

        return $result;
    }

    /**
     * @param string[]      $assetIds
     * @param string[]|null $definitionIds
     *
     * @return array{array<string, Asset>, array<string, array<string, array{definitionId: string, locale: ?string, versions: list<array<string, mixed>>, conflict: bool}>>, bool}
     */
    private function getDateTargets(\DateTimeImmutable $date, array $assetIds, ?array $definitionIds): array
    {
        $assetIds = array_values(array_unique($assetIds));
        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);
        $assets = [];
        foreach (array_chunk($assetIds, self::CHUNK) as $chunk) {
            foreach ($assetRepository->findByIds($chunk) as $asset) {
                $assets[$asset->getId()] = $asset;
            }
        }
        if (count($assets) !== count($assetIds)) {
            throw new BadRequestHttpException('Some assets were not found');
        }

        $this->attributeFilterChecker->preloadForCurrentUser($assets);
        $truncated = false;
        $now = new \DateTimeImmutable();
        foreach ($assets as $asset) {
            if (!$this->security->isGranted(AssetVoter::EDIT_ATTRIBUTES, $asset)) {
                throw new AccessDeniedHttpException(sprintf('Unauthorized to edit asset "%s"', $asset->getId()));
            }
            $workspace = $asset->getWorkspace();
            if (!$workspace->isAttributeHistoryEnabled()) {
                throw new BadRequestHttpException('Attribute history is disabled on this workspace');
            }
            $retention = $workspace->getAttributeHistoryRetentionDelay();
            if ($retention > 0 && $date < $now->modify(sprintf('-%d days', $retention))) {
                $truncated = true;
            }
        }

        $sequence = (int) $date->format('U') * 1_000_000 + (int) $date->format('u');
        $targets = [];
        foreach (array_chunk($assetIds, self::CHUNK) as $chunk) {
            foreach ($this->loadVersions($chunk, $sequence + 1, $definitionIds) as $version) {
                $key = AttributeStateReader::key($version['definitionId'], $version['locale']);
                $targets[$version['assetId']][$key] ??= [
                    'definitionId' => $version['definitionId'],
                    'locale' => $version['locale'],
                    'versions' => [],
                    'conflict' => false,
                ];
                $targets[$version['assetId']][$key]['versions'][] = $version;
            }
        }

        return [$assets, $targets, $truncated];
    }

    /**
     * @param list<array<string, mixed>> $undone the versions to undo
     *
     * @return array<string, array<string, array{definitionId: string, locale: ?string, versions: list<array<string, mixed>>, conflict: bool}>>
     */
    private function getUndoTargets(array $undone): array
    {
        /** @var array<string, array<string, array{sequence: int, ids: array<string, true>}>> $undoneByKey */
        $undoneByKey = [];
        foreach ($undone as $version) {
            $key = AttributeStateReader::key($version['definitionId'], $version['locale']);
            $entry = $undoneByKey[$version['assetId']][$key] ?? ['sequence' => PHP_INT_MAX, 'ids' => []];
            $entry['sequence'] = min($entry['sequence'], $version['sequence']);
            $entry['ids'][$version['id']] = true;
            $undoneByKey[$version['assetId']][$key] = $entry;
        }

        $targets = [];
        foreach (array_chunk(array_keys($undoneByKey), self::CHUNK) as $chunk) {
            $minSequence = PHP_INT_MAX;
            foreach ($chunk as $assetId) {
                foreach ($undoneByKey[$assetId] as $entry) {
                    $minSequence = min($minSequence, $entry['sequence']);
                }
            }

            foreach ($this->loadVersions($chunk, $minSequence, null) as $version) {
                $key = AttributeStateReader::key($version['definitionId'], $version['locale']);
                $entry = $undoneByKey[$version['assetId']][$key] ?? null;
                if (null === $entry || $version['sequence'] < $entry['sequence']) {
                    continue;
                }

                $targets[$version['assetId']][$key] ??= [
                    'definitionId' => $version['definitionId'],
                    'locale' => $version['locale'],
                    'versions' => [],
                    'conflict' => false,
                ];
                $targets[$version['assetId']][$key]['versions'][] = $version;
                if (!isset($entry['ids'][$version['id']])) {
                    $targets[$version['assetId']][$key]['conflict'] = true;
                }
            }
        }

        return $targets;
    }

    /**
     * @param array<string, Asset>                                                                                                             $assets
     * @param array<string, array<string, array{definitionId: string, locale: ?string, versions: list<array<string, mixed>>, conflict: bool}>> $targets
     * @param array<string, mixed>                                                                                                             $result
     *
     * @return array<string, array<string, array{definition: AttributeDefinition, locale: ?string, remove: list<string>, add: list<array<string, mixed>>}>> asset ID => definition|locale => change
     */
    private function computeChanges(array $assets, array $targets, bool $overwrite, array &$result): array
    {
        $definitions = $this->getDefinitions($targets);
        $changes = [];
        foreach (array_chunk(array_keys($targets), self::CHUNK) as $chunk) {
            $current = $this->stateReader->read($chunk);
            foreach ($chunk as $assetId) {
                $asset = $assets[$assetId];
                $filtered = null;
                foreach ($targets[$assetId] as $key => $target) {
                    $items = $current[$assetId][$key]['items'] ?? [];
                    $rewind = $this->replayer->rewind($items, $target['versions']);
                    if ($rewind->broken) {
                        ++$result['unavailable'];
                        continue;
                    }

                    $definition = $definitions[$target['definitionId']] ?? null;
                    $filtered ??= $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredAttributes();
                    if (null === $definition
                        || in_array($definition->getId(), $filtered, true)
                        || !$this->access->canView($definition)
                        || !$this->access->canEdit($definition)) {
                        ++$result['notEditable'];
                        continue;
                    }

                    [$remove, $add] = self::diff($items, $rewind->state);
                    if (empty($remove) && empty($add)) {
                        ++$result['unchanged'];
                        continue;
                    }

                    if ($target['conflict'] || !$rewind->clean) {
                        ++$result['conflicts'];
                        if (!$overwrite) {
                            continue;
                        }
                    }

                    ++$result['changes'];
                    $changes[$assetId][$key] = [
                        'definition' => $definition,
                        'locale' => $target['locale'],
                        'remove' => $remove,
                        'add' => $add,
                    ];
                }
            }
        }
        $result['assets'] = count($changes);

        return $changes;
    }

    /**
     * The IDs of the current attributes missing from the target, and the target items missing from the current ones.
     *
     * @param list<array<string, mixed>> $current
     * @param list<array<string, mixed>> $target
     *
     * @return array{list<string>, list<array<string, mixed>>}
     */
    private static function diff(array $current, array $target): array
    {
        $add = [];
        foreach ($target as $item) {
            $found = false;
            foreach ($current as $i => $currentItem) {
                if ((string) $currentItem['value'] === (string) $item['value']) {
                    unset($current[$i]);
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $add[] = $item;
            }
        }

        return [array_values(array_map(static fn (array $item): string => (string) $item['id'], $current)), $add];
    }

    /**
     * @param array<string, Asset>                                                                                                                         $assets
     * @param array<string, array<string, array{definition: AttributeDefinition, locale: ?string, remove: list<string>, add: list<array<string, mixed>>}>> $changes
     */
    private function apply(array $assets, array $changes, ?JwtInterface $userOrClient): void
    {
        /** @var array<string, list<string>> $assetIdsByWorkspace */
        $assetIdsByWorkspace = [];
        foreach (array_keys($changes) as $assetId) {
            $assetIdsByWorkspace[$assets[$assetId]->getWorkspaceId()][] = (string) $assetId;
        }

        // Every change of an asset goes in the same batch: its deletions and the values written
        // again are then a single write, logged and versioned as such. The batches are bounded
        // by assets, which also bounds the attribute IDs bound by a deletion.
        foreach ($assetIdsByWorkspace as $workspaceId => $assetIds) {
            foreach (array_chunk($assetIds, self::CHUNK) as $chunk) {
                $input = new AssetAttributeBatchUpdateInput();
                $input->actions = self::createActions(array_intersect_key($changes, array_flip($chunk)));
                $this->batchAttributeManager->handleBatch((string) $workspaceId, [], $input, $userOrClient, true);
            }
        }
    }

    /**
     * @param array<string, array<string, array{definition: AttributeDefinition, locale: ?string, remove: list<string>, add: list<array<string, mixed>>}>> $changes
     *
     * @return list<AttributeActionInput> the deletions first: a single-valued attribute is then written again
     */
    private static function createActions(array $changes): array
    {
        /** @var array<string, AttributeActionInput> $actions */
        $actions = [];
        foreach ($changes as $assetId => $assetChanges) {
            $assetId = (string) $assetId;
            foreach ($assetChanges as $change) {
                $definition = $change['definition'];
                if (!empty($change['remove'])) {
                    $action = $actions['delete|'.$definition->getId()] ??= self::createAction(BatchAttributeManager::ACTION_DELETE, $definition, null);
                    $action->assets[] = $assetId;
                    array_push($action->ids, ...$change['remove']);
                }

                foreach ($change['add'] as $item) {
                    $type = $definition->isMultiple() ? BatchAttributeManager::ACTION_ADD : BatchAttributeManager::ACTION_SET;
                    unset($item['id']);
                    $actionKey = $type.'|'.$definition->getId().'|'.($change['locale'] ?? '').'|'.json_encode($item, JSON_THROW_ON_ERROR);
                    $action = $actions[$actionKey] ??= self::createAction($type, $definition, $change['locale'], $item);
                    $action->assets[] = $assetId;
                }
            }
        }

        uksort($actions, static fn (string $a, string $b): int => [!str_starts_with($a, 'delete|'), $a] <=> [!str_starts_with($b, 'delete|'), $b]);

        return array_values($actions);
    }

    /**
     * @param array<string, mixed>|null $item
     */
    private static function createAction(string $type, AttributeDefinition $definition, ?string $locale, ?array $item = null): AttributeActionInput
    {
        $action = new AttributeActionInput();
        $action->action = $type;
        $action->definitionId = $definition->getId();
        $action->locale = $locale;
        $action->assets = [];
        if (BatchAttributeManager::ACTION_DELETE === $type) {
            $action->ids = [];

            return $action;
        }

        // The stored value, normalized again by the attribute type to the same stored value
        $action->value = $item['value'];
        $action->position = $item['position'] ?? 0;
        $action->origin = Attribute::ORIGIN_LABELS[$item['origin'] ?? Attribute::ORIGIN_HUMAN] ?? null;
        $action->originVendor = $item['originVendor'] ?? null;
        $action->originVendorContext = $item['originVendorContext'] ?? null;
        $action->originUserId = $item['originUserId'] ?? null;
        $action->confidence = $item['confidence'] ?? null;
        $action->annotations = $item['annotations'] ?? null;
        $action->status = Attribute::STATUS_LABELS[Attribute::STATUS_VALID];

        return $action;
    }

    /**
     * @param string[] $assetIds
     *
     * @return array<string, Asset> the assets whose attributes the user may edit, in a workspace keeping their history
     */
    private function getEditableAssets(array $assetIds): array
    {
        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);
        $assets = [];
        foreach (array_chunk(array_values($assetIds), self::CHUNK) as $chunk) {
            $loaded = $assetRepository->findByIds($chunk);
            $this->attributeFilterChecker->preloadForCurrentUser($loaded);
            foreach ($loaded as $asset) {
                if ($asset->getWorkspace()->isAttributeHistoryEnabled()
                    && $this->security->isGranted(AssetVoter::EDIT_ATTRIBUTES, $asset)) {
                    $assets[$asset->getId()] = $asset;
                }
            }
        }

        return $assets;
    }

    /**
     * @param string[] $versionIds
     *
     * @return list<array<string, mixed>>
     */
    private function getVersions(array $versionIds): array
    {
        $versions = [];
        foreach (array_chunk(array_values(array_unique($versionIds)), self::CHUNK) as $chunk) {
            array_push($versions, ...$this->createVersionQuery()
                ->andWhere('v.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getScalarResult());
        }

        return array_map(self::normalizeVersion(...), $versions);
    }

    /**
     * The versions of the next assets of an operation (by asset ID).
     *
     * @return array{list<array<string, mixed>>, ?string} the versions, and the last asset ID when more assets are left
     */
    private function getOperationVersions(string $operationId, ?string $cursor): array
    {
        $queryBuilder = $this->em->createQueryBuilder()
            ->select('IDENTITY(v.asset) AS assetId')
            ->from(AttributeVersion::class, 'v')
            ->andWhere('v.operationId = :operation')
            ->setParameter('operation', $operationId)
            ->groupBy('assetId')
            ->orderBy('assetId', 'ASC')
            ->setMaxResults(InputLimits::MAX_IDS + 1);
        if (null !== $cursor) {
            $queryBuilder
                ->andWhere('IDENTITY(v.asset) > :cursor')
                ->setParameter('cursor', $cursor);
        }
        $assetIds = array_map(strval(...), $queryBuilder->getQuery()->getSingleColumnResult());

        $next = null;
        if (count($assetIds) > InputLimits::MAX_IDS) {
            $assetIds = array_slice($assetIds, 0, InputLimits::MAX_IDS);
            $next = $assetIds[array_key_last($assetIds)];
        }

        $versions = [];
        foreach (array_chunk($assetIds, self::CHUNK) as $chunk) {
            array_push($versions, ...$this->createVersionQuery()
                ->andWhere('v.operationId = :operation')
                ->andWhere('v.asset IN (:assets)')
                ->setParameter('operation', $operationId)
                ->setParameter('assets', $chunk)
                ->getQuery()
                ->getScalarResult());
        }

        return [array_map(self::normalizeVersion(...), $versions), $next];
    }

    /**
     * @param string[]      $assetIds
     * @param string[]|null $definitionIds
     *
     * @return list<array<string, mixed>> the versions of the assets from this sequence, the most recent first
     */
    private function loadVersions(array $assetIds, int $minSequence, ?array $definitionIds): array
    {
        $queryBuilder = $this->createVersionQuery()
            ->andWhere('v.asset IN (:assets)')
            ->andWhere('v.sequence >= :sequence')
            ->setParameter('assets', $assetIds)
            ->setParameter('sequence', $minSequence)
            ->addOrderBy('v.sequence', 'DESC')
            ->addOrderBy('v.id', 'DESC');
        if (null !== $definitionIds) {
            if (empty($definitionIds)) {
                return [];
            }
            $queryBuilder
                ->andWhere('v.definition IN (:definitions)')
                ->setParameter('definitions', $definitionIds);
        }

        return array_map(self::normalizeVersion(...), $queryBuilder->getQuery()->getScalarResult());
    }

    private function createVersionQuery(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select(
                'v.id AS id',
                'IDENTITY(v.asset) AS assetId',
                'IDENTITY(v.definition) AS definitionId',
                'v.locale AS locale',
                'v.sequence AS sequence',
                'v.removed AS removed',
                'v.added AS added',
                'v.patch AS patch',
                'v.baseHash AS baseHash',
                'v.resultHash AS resultHash',
            )
            ->from(AttributeVersion::class, 'v');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function normalizeVersion(array $row): array
    {
        $decode = static fn (mixed $value): array => \is_string($value) ? (json_decode($value, true) ?? []) : ($value ?? []);

        return [
            'id' => (string) $row['id'],
            'assetId' => (string) $row['assetId'],
            'definitionId' => (string) $row['definitionId'],
            'locale' => null !== $row['locale'] && '' !== $row['locale'] ? (string) $row['locale'] : null,
            'sequence' => (int) $row['sequence'],
            'removed' => $decode($row['removed']),
            'added' => $decode($row['added']),
            'patch' => $row['patch'],
            'baseHash' => $row['baseHash'],
            'resultHash' => $row['resultHash'],
        ];
    }

    /**
     * @param array<string, array<string, array{definitionId: string}>> $targets
     *
     * @return array<string, AttributeDefinition>
     */
    private function getDefinitions(array $targets): array
    {
        $ids = [];
        foreach ($targets as $assetTargets) {
            foreach ($assetTargets as $target) {
                $ids[$target['definitionId']] = true;
            }
        }
        if (empty($ids)) {
            return [];
        }

        $definitions = [];
        foreach ($this->em->getRepository(AttributeDefinition::class)->findBy(['id' => array_keys($ids)]) as $definition) {
            $definitions[$definition->getId()] = $definition;
        }

        return $definitions;
    }
}
