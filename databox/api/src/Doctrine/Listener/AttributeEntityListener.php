<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Attribute\AttributeInterface;
use App\Consumer\Handler\Search\AttributeEntityDelete;
use App\Consumer\Handler\Search\AttributeEntityStatusChanged;
use App\Consumer\Handler\Search\AttributeEntityUpdate;
use App\Consumer\MessageDeduplication;
use App\Entity\Core\AttributeEntity;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(Events::onFlush)]
final class AttributeEntityListener
{
    public bool $disabled = false;

    public function __construct(
        private readonly PostFlushStack $postFlushStack,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if ($this->disabled) {
            return;
        }

        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ($uow->getScheduledEntityUpdates() as $entityUpdate) {
            if ($entityUpdate instanceof AttributeEntity) {
                $changeSet = $uow->getEntityChangeSet($entityUpdate);
                $locales = [];
                if ($changeSet['value'] ?? false) {
                    $locales[AttributeInterface::NO_LOCALE] = true;
                }
                if (\is_array($change = $changeSet['translations'] ?? null)) {
                    [$old, $new] = $change;
                    $locales += $this->getChangedLocales($old, $new, strict: true);
                }
                if (\is_array($change = $changeSet['synonyms'] ?? null)) {
                    [$old, $new] = $change;
                    $locales += $this->getChangedLocales($old, $new, strict: false);
                }
                if (\is_array($change = $changeSet['status'] ?? null)) {
                    [$old, $new] = $change;
                    // Pending and rejected values are both left out of the asset documents
                    if ((AttributeEntity::STATUS_APPROVED === $old) !== (AttributeEntity::STATUS_APPROVED === $new)) {
                        $this->postFlushStack->addBusMessage(new AttributeEntityStatusChanged(
                            $entityUpdate->getId(),
                            $entityUpdate->getList()->getId(),
                            $entityUpdate->getWorkspaceId(),
                        ));
                    }
                }
                if (!empty($locales)) {
                    $this->postFlushStack->addBusMessage(MessageDeduplication::coalesce(new AttributeEntityUpdate(
                        $entityUpdate->getId(),
                        array_keys($locales),
                    )));
                }
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof AttributeEntity) {
                $this->postFlushStack->addBusMessage(new AttributeEntityDelete(
                    $entity->getId(),
                    $entity->getList()->getId(),
                    $entity->getWorkspaceId(),
                ));
            }
        }
    }

    /**
     * Locales whose entry differs between the two maps, added and removed ones included.
     *
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     *
     * @return array<string, true>
     */
    private function getChangedLocales(?array $old, ?array $new, bool $strict): array
    {
        $locales = [];
        foreach (array_unique([...array_keys($old ?? []), ...array_keys($new ?? [])]) as $locale) {
            $changed = $strict
                ? ($old[$locale] ?? null) !== ($new[$locale] ?? null)
                : ($old[$locale] ?? null) != ($new[$locale] ?? null);
            if ($changed) {
                $locales[$locale] = true;
            }
        }

        return $locales;
    }
}
