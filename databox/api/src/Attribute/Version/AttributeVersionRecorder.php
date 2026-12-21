<?php

declare(strict_types=1);

namespace App\Attribute\Version;

use App\Audit\AuditContext;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeVersion;
use App\Entity\Core\Workspace;
use App\Model\AuditActorTypeEnum;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Compares the values of assets before and after a write (see AttributeStateReader) and records
 * one AttributeVersion per changed attribute (asset, definition, locale): the values removed
 * (with their metadata) and the values added. A long text replaced by another one is stored as
 * a patch going from the new text back to the old one, without any full copy of either text.
 *
 * The initial filling of an empty attribute (initial or fallback values) is not versioned.
 */
final class AttributeVersionRecorder
{
    /**
     * Below this length (in bytes), a replaced text is stored in full.
     */
    final public const int TEXT_DIFF_MIN_LENGTH = 512;

    private const array INITIAL_ORIGINS = [
        Attribute::ORIGIN_INITIAL,
        Attribute::ORIGIN_FALLBACK,
        Attribute::ORIGIN_FALLBACK_PERSISTED,
    ];

    /**
     * Turned off to write attribute values without versioning them.
     */
    public static bool $enabled = true;

    private static int $lastSequence = 0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditContext $auditContext,
        private readonly AttributeTextPatcher $textPatcher,
    ) {
    }

    /**
     * The order of the versions: microseconds since the epoch, strictly increasing in a process.
     */
    public static function nextSequence(): int
    {
        $sequence = (int) (microtime(true) * 1_000_000);
        if ($sequence <= self::$lastSequence) {
            $sequence = self::$lastSequence + 1;
        }

        return self::$lastSequence = $sequence;
    }

    /**
     * @param array<string, array<string, array{definitionId: string, locale: ?string, items: list<array<string, mixed>>}>> $before     see AttributeStateReader::read()
     * @param array<string, array<string, array{definitionId: string, locale: ?string, items: list<array<string, mixed>>}>> $after      see AttributeStateReader::read()
     * @param array<string, Workspace|null>                                                                                 $workspaces the workspace of each asset to version
     * @param bool                                                                                                          $inOnFlush  whether it runs in an onFlush listener
     *
     * @return int the number of versions recorded
     */
    public function record(array $before, array $after, array $workspaces, bool $inOnFlush = false): int
    {
        if (!self::$enabled) {
            return 0;
        }

        $context = null;
        $count = 0;
        foreach ($workspaces as $assetId => $workspace) {
            if (!$workspace instanceof Workspace || !$workspace->isAttributeHistoryEnabled()) {
                continue;
            }

            $assetId = (string) $assetId;
            $old = $before[$assetId] ?? [];
            $new = $after[$assetId] ?? [];
            foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
                $oldItems = $old[$key]['items'] ?? [];
                $newItems = $new[$key]['items'] ?? [];
                [$removed, $added] = self::diff($oldItems, $newItems);
                if (empty($removed) && empty($added)) {
                    continue;
                }
                if (empty($oldItems) && self::isInitialFilling($newItems)) {
                    continue;
                }

                $entry = $old[$key] ?? $new[$key];
                $context ??= $this->auditContext->resolve();
                $this->persist($this->createVersion($assetId, $workspace, $entry['definitionId'], $entry['locale'], $removed, $added, $context), $inOnFlush);
                ++$count;
            }
        }

        return $count;
    }

    /**
     * The items of $old whose value is not in $new, and the values of $new not in $old.
     *
     * @param list<array<string, mixed>> $old
     * @param list<array<string, mixed>> $new
     *
     * @return array{list<array<string, mixed>>, list<string>}
     */
    private static function diff(array $old, array $new): array
    {
        $newValues = array_map(static fn (array $item): string => (string) $item['value'], $new);
        $removed = [];
        foreach ($old as $item) {
            $index = array_search((string) $item['value'], $newValues, true);
            if (false === $index) {
                $removed[] = $item;
            } else {
                unset($newValues[$index]);
            }
        }

        return [AttributeHistoryReplayer::sort($removed), array_values($newValues)];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private static function isInitialFilling(array $items): bool
    {
        foreach ($items as $item) {
            if (!in_array((int) $item['origin'], self::INITIAL_ORIGINS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $removed
     * @param list<string>               $added
     * @param array<string, mixed>       $context see AuditContext::resolve()
     */
    private function createVersion(
        string $assetId,
        Workspace $workspace,
        string $definitionId,
        ?string $locale,
        array $removed,
        array $added,
        array $context,
    ): AttributeVersion {
        $version = new AttributeVersion();
        $version->setAsset($this->em->getReference(Asset::class, $assetId));
        $version->setDefinition($this->em->getReference(AttributeDefinition::class, $definitionId));
        $version->setWorkspaceId($workspace->getId());
        $version->setLocale($locale);
        $version->setSequence(self::nextSequence());
        $version->setOperationId($context['correlationId']);
        $version->setActorType(AuditActorTypeEnum::from($context['actorType']));
        $version->setUserId($context['userId']);
        $version->setUserName($context['userName']);
        $version->setClientId($context['clientId']);

        $removed = array_map(static function (array $item): array {
            unset($item['id']);

            return $item;
        }, $removed);

        if (1 === count($removed) && 1 === count($added)) {
            $oldText = (string) $removed[0]['value'];
            $newText = $added[0];
            if (strlen($oldText) >= self::TEXT_DIFF_MIN_LENGTH && strlen($newText) >= self::TEXT_DIFF_MIN_LENGTH) {
                $patch = $this->textPatcher->makeExact($newText, $oldText);
                if (null !== $patch && strlen($patch) < strlen($oldText)) {
                    $version->setPatch($patch, AttributeTextPatcher::hash($newText), AttributeTextPatcher::hash($oldText));
                    $removed[0]['value'] = null;
                    $added = [];
                }
            }
        }

        $version->setRemoved($removed);
        $version->setAdded($added);

        return $version;
    }

    private function persist(AttributeVersion $version, bool $inOnFlush): void
    {
        if (!$inOnFlush) {
            $this->em->persist($version);

            return;
        }

        $uow = $this->em->getUnitOfWork();
        $uow->persist($version);
        $uow->computeChangeSet($this->em->getClassMetadata(AttributeVersion::class), $version);
    }
}
