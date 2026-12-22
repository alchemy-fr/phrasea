<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Attribute;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeDefinitionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly class AttributeMigrateToEntityListHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private AttributeDefinitionRepository $attributeDefinitionRepository,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(AttributeMigrateToEntityList $message): void
    {
        /** @var AttributeDefinition $attributeDefinition */
        $attributeDefinition = DoctrineUtil::findStrictByRepo($this->attributeDefinitionRepository, $message->id);

        if ($attributeDefinition->getType() !== EntityAttributeType::getName()) {
            throw new \LogicException(sprintf('Attribute definition "%s" is not of type "%s"', $attributeDefinition->getId(), EntityAttributeType::getName()));
        }
        $entityList = $attributeDefinition->getEntityList();
        if (empty($entityList)) {
            throw new \LogicException(sprintf('Attribute definition "%s" does not have an entity list', $attributeDefinition->getId()));
        }

        $this->em->wrapInTransaction(function () use ($attributeDefinition) {
            $entityList = $attributeDefinition->getEntityList();

            $params = [
                'list' => $entityList->getId(),
                'def' => $attributeDefinition->getId(),
            ];

            // Values that are already the ID of an entity of the list are left as they are: written since the type
            // change, or converted by a previous delivery of the message.
            $this->em->getConnection()->executeQuery(<<<SQL
                INSERT INTO attribute_entity (id, status, position, list_id, workspace_id, value, updated_at, created_at)
                SELECT gen_random_uuid(), :status, MIN(a.position), :list, :ws, a.value, MAX(a.updated_at), MIN(a.created_at)
                FROM attribute a
                WHERE a.definition_id = :def AND a.value != ''
                    AND NOT EXISTS (
                        SELECT 1 FROM attribute_entity e
                        WHERE e.list_id = :list AND e.placeholder = false AND e.value = a.value
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM attribute_entity e
                        WHERE e.list_id = :list AND CAST(e.id AS TEXT) = a.value
                    )
                GROUP BY a.value
            SQL, array_merge($params, [
                'ws' => $attributeDefinition->getWorkspaceId(),
                'status' => $entityList->isApproveNewValues() ? AttributeEntity::STATUS_APPROVED : AttributeEntity::STATUS_PENDING,
            ]));

            // A list may hold homonyms: the approved one comes first, then the closest to the root
            $this->em->getConnection()->executeQuery(<<<SQL
                UPDATE attribute AS a
                SET value = CAST(e.id AS TEXT)
                FROM (
                    SELECT id, value, ROW_NUMBER() OVER (
                        PARTITION BY value ORDER BY status, hierarchy_depth, position, id
                    ) AS homonym_rank
                    FROM attribute_entity
                    WHERE list_id = :list AND placeholder = false
                ) AS e
                WHERE a.definition_id = :def AND e.homonym_rank = 1 AND e.value = a.value
            SQL, $params);
        });

        // Once the values are converted, so that the assets are indexed with them
        if ($message->reindexAssets) {
            $this->bus->dispatch(new AttributeDefinitionReindexAssets($attributeDefinition->getId()));
        }
    }
}
