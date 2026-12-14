<?php

declare(strict_types=1);

namespace App\Attribute\Hierarchy;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Consumer\Handler\Hierarchy\EntityHierarchyChanged;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Flattens the hierarchy of a list: every entity at the top level, the placeholders (empty levels) removed and the
 * attribute definitions no longer bound to hierarchy depths.
 *
 * Plain DQL, which the Doctrine listeners do not see: the placeholders are removed from the index here, the entities
 * and the assets holding them (their indexed branches change) are reindexed asynchronously (EntityHierarchyChanged).
 * The rows are changed synchronously, so that the list is flat as soon as its flag is turned off (flagged again, it
 * starts from a flat list).
 */
final readonly class EntityListFlattener
{
    private const int CHUNK_SIZE = 200;

    public function __construct(
        private EntityManagerInterface $em,
        private SearchIndexer $searchIndexer,
        private MessageBusInterface $bus,
    ) {
    }

    public function flatten(string $listId, string $workspaceId): void
    {
        $placeholderIds = array_map(strval(...), $this->em->createQuery(
            'SELECT e.id FROM '.AttributeEntity::class.' e WHERE e.list = :list AND e.placeholder = true',
        )->setParameter('list', $listId)->getSingleColumnResult());

        /** @var list<array{id: string, options: array<string, mixed>|null}> $definitions */
        $definitions = $this->em->createQuery('SELECT d.id, d.options FROM '.AttributeDefinition::class.' d WHERE d.entityList = :list')
            ->setParameter('list', $listId)
            ->getArrayResult();

        $this->em->wrapInTransaction(function () use ($listId, $definitions): void {
            $this->em->createQuery('UPDATE '.AttributeEntity::class.' e SET e.parent = NULL, e.hierarchyDepth = 0 WHERE e.list = :list')
                ->setParameter('list', $listId)
                ->execute();
            $this->em->createQuery('DELETE FROM '.AttributeEntity::class.' e WHERE e.list = :list AND e.placeholder = true')
                ->setParameter('list', $listId)
                ->execute();
            foreach ($definitions as $definition) {
                $options = AttributeDefinition::withoutHierarchyDepths($definition['options']);
                if ($options === $definition['options']) {
                    continue;
                }
                $this->em->createQuery('UPDATE '.AttributeDefinition::class.' d SET d.options = :options WHERE d.id = :id')
                    ->setParameter('options', $options, Types::JSON)
                    ->setParameter('id', $definition['id'])
                    ->execute();
            }
        });

        foreach (array_chunk($placeholderIds, self::CHUNK_SIZE) as $chunk) {
            $this->searchIndexer->scheduleObjectsIndex(AttributeEntity::class, $chunk, Operation::Delete);
        }
        $this->bus->dispatch(new EntityHierarchyChanged($workspaceId, $listId, null));
    }
}
