<?php

declare(strict_types=1);

namespace App\Attribute\Hierarchy;

use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * A hierarchy placeholder (an empty level) is never a value, and a definition bound to hierarchy depths only
 * accepts the entities within those depths.
 */
final readonly class EntityHierarchyValueValidator
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return string[]|null
     */
    public function validate(AttributeDefinition $definition, mixed $value): ?array
    {
        $list = $definition->getEntityList();
        if (null === $list) {
            return null;
        }
        if (\is_array($value)) {
            $value = $value['id'] ?? null;
        }
        if (!\is_string($value) || !Uuid::isValid($value)) {
            return null;
        }

        $entity = $this->em->find(AttributeEntity::class, $value);
        if (!$entity instanceof AttributeEntity || $entity->getList() !== $list) {
            // Left to AttributeValidator, which checks the list of the entity for every definition
            return null;
        }
        if ($entity->isPlaceholder()) {
            return ['A hierarchy placeholder cannot be selected'];
        }
        if (!$definition->acceptsHierarchyDepth($entity->getHierarchyDepth())) {
            return [sprintf('"%s" is not at the hierarchy levels of attribute "%s"', $entity->getValue(), $definition->getName())];
        }

        return null;
    }
}
