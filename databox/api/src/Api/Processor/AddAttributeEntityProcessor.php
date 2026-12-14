<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Traits\ParameterValuesTrait;
use App\Attribute\Hierarchy\EntityHierarchyManager;
use App\Consumer\Handler\Entity\AttributeEntityPendingNotify;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\Voter\AttributeEntityVoter;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates a value of an entity list.
 *
 * With `?reuse=true` (an attribute field adding the value typed in), a value already at that level of the list
 * (same parent, same value and same note) that the user may read is answered instead of being duplicated, and a
 * rejected one is refused. Without it, homonyms are created as asked: an import or a synchronization tells them
 * apart by fields that the comparison ignores (externalId…).
 *
 * @implements ProcessorInterface<AttributeEntity, AttributeEntity>
 */
class AddAttributeEntityProcessor implements ProcessorInterface
{
    use ParameterValuesTrait;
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
        if (self::getParameterValue($operation, 'reuse', false)) {
            $existing = $this->findReusable($data);
            if ($existing instanceof AttributeEntity) {
                if (AttributeEntity::STATUS_REJECTED === $existing->getStatus()) {
                    throw new UnprocessableEntityHttpException(sprintf('Value "%s" was rejected from the list', $existing->getValue()));
                }

                return $existing;
            }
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

    private function findReusable(AttributeEntity $data): ?AttributeEntity
    {
        $candidates = $this->repository->findBy([
            'list' => $data->getList(),
            'parent' => $data->getParent(),
            'value' => $data->getValue(),
            'note' => $data->getNote(),
            'placeholder' => $data->isPlaceholder(),
        ], ['status' => 'ASC', 'createdAt' => 'ASC']);

        foreach ($candidates as $candidate) {
            if (AttributeEntity::STATUS_REJECTED === $candidate->getStatus() || $this->isGranted(AttributeEntityVoter::READ, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
