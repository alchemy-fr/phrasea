<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\AddFreeEntityValueInput;
use App\Attribute\Hierarchy\EntityHierarchyManager;
use App\Consumer\Handler\Entity\AttributeEntityPendingNotify;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\Voter\AttributeDefinitionVoter;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Adds a typed value to the list of an entity definition, the list accepting new values from
 * attribute fields ("Accept new values from attribute fields"), under the
 * given parent (the top level without one), at a depth the definition accepts. A value of that
 * name already under the parent is reused rather than duplicated.
 *
 * @implements ProcessorInterface<AddFreeEntityValueInput, AttributeEntity>
 */
class AddFreeEntityValueProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeEntityRepository $repository,
        private readonly MessageBusInterface $bus,
        private readonly EntityHierarchyManager $hierarchyManager,
    ) {
    }

    /**
     * @param AddFreeEntityValueInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): AttributeEntity
    {
        $definition = DoctrineUtil::findStrict($this->em, AttributeDefinition::class, (string) $data->definitionId);
        $this->denyAccessUnlessGranted(AttributeDefinitionVoter::ADD_FREE_ENTITY, $definition);
        $list = $definition->getEntityList();
        $value = trim((string) $data->value);

        $parent = null;
        if (null !== $data->parentId) {
            $parent = $this->repository->find($data->parentId);
            if (!$parent instanceof AttributeEntity || $parent->getList() !== $list) {
                throw new UnprocessableEntityHttpException(sprintf('Entity "%s" not found in the list of the attribute', $data->parentId));
            }
        }

        $depth = null !== $parent ? $parent->getHierarchyDepth() + 1 : 0;
        if (!$definition->acceptsHierarchyDepth($depth)) {
            throw new UnprocessableEntityHttpException(sprintf('No value can be added at this level of the hierarchy: attribute "%s" only accepts other levels', $definition->getName()));
        }

        $existing = $this->repository->findOneBy(['list' => $list, 'parent' => $parent, 'value' => $value]);
        if ($existing instanceof AttributeEntity) {
            if (AttributeEntity::STATUS_REJECTED === $existing->getStatus()) {
                throw new UnprocessableEntityHttpException(sprintf('Value "%s" was rejected from the list', $value));
            }

            return $existing;
        }

        $entity = new AttributeEntity();
        $entity->setList($list);
        $entity->setParent($parent);
        $entity->setValue($value);
        $entity->setCreatorId($this->getStrictUserOrOAuthClient()->getUserIdentifier());
        if (!$list->isApproveNewValues() && !$this->isGranted(EntityListVoter::EDIT_VALUES, $list)) {
            $entity->setStatus(AttributeEntity::STATUS_PENDING);
        }
        $this->hierarchyManager->placeNew($entity);

        $this->em->persist($entity);
        $this->em->flush();

        if (AttributeEntity::STATUS_PENDING === $entity->getStatus()) {
            $this->bus->dispatch(new AttributeEntityPendingNotify($entity->getId()));
        }

        return $entity;
    }
}
