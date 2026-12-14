<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Attribute\Hierarchy\EntityHierarchyManager;
use App\Consumer\Handler\Entity\AttributeEntityPendingNotify;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates a value of an entity list. A value already at that level of the list (same parent, same value and same
 * note, the note telling homonyms apart) is answered instead of being duplicated: a field typing a value twice,
 * or two users proposing the same one, share it. A rejected one is refused.
 *
 * @implements ProcessorInterface<AttributeEntity, AttributeEntity>
 */
class AddAttributeEntityProcessor implements ProcessorInterface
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
     * @param AttributeEntity $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): AttributeEntity
    {
        $data->setValue(trim((string) $data->getValue()));
        $existing = $this->repository->findOneBy([
            'list' => $data->getList(),
            'parent' => $data->getParent(),
            'value' => $data->getValue(),
            'note' => $data->getNote(),
            'placeholder' => $data->isPlaceholder(),
        ], ['status' => 'ASC', 'createdAt' => 'ASC']);
        if ($existing instanceof AttributeEntity) {
            if (AttributeEntity::STATUS_REJECTED === $existing->getStatus()) {
                throw new UnprocessableEntityHttpException(sprintf('Value "%s" was rejected from the list', $existing->getValue()));
            }

            return $existing;
        }

        $data->setCreatorId($this->getStrictUserOrOAuthClient()->getUserIdentifier());

        if (!$data->getList()->isApproveNewValues() && !$this->isGranted(EntityListVoter::EDIT_VALUES, $data->getList())) {
            $data->setStatus(AttributeEntity::STATUS_PENDING);
        }

        $this->hierarchyManager->placeNew($data);

        $this->em->persist($data);
        $this->em->flush();

        if (AttributeEntity::STATUS_PENDING === $data->getStatus()) {
            $this->bus->dispatch(new AttributeEntityPendingNotify($data->getId()));
        }

        return $data;
    }
}
