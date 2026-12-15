<?php

declare(strict_types=1);

namespace App\Api\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Attribute\Hierarchy\EntityHierarchyManager;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

/**
 * PATCH of an entity: a new parent or position moves it in the list hierarchy.
 *
 * @implements ProcessorInterface<AttributeEntity, AttributeEntity>
 */
final readonly class AttributeEntityHierarchyProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private EntityHierarchyManager $hierarchyManager,
    ) {
    }

    /**
     * @param AttributeEntity $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): AttributeEntity
    {
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($data);
        $parentChanged = ($original['parent'] ?? null) !== $data->getParent();
        $originalList = $original['list'] ?? null;
        if ($originalList instanceof EntityList && $originalList->getId() !== $data->getListId()) {
            $this->hierarchyManager->assertCanChangeList($data);
        }

        $this->hierarchyManager->place($data, $parentChanged || $this->isPositionGiven($context));

        return $data;
    }

    /**
     * The stored position says nothing of the order: siblings never moved all hold 0 (ordered by value),
     * so a position equal to the stored one is still a move.
     *
     * @param array<string, mixed> $context
     */
    private function isPositionGiven(array $context): bool
    {
        $request = $context['request'] ?? null;
        if (!$request instanceof Request) {
            return false;
        }

        try {
            return array_key_exists('position', $request->toArray());
        } catch (JsonException) {
            return false;
        }
    }
}
