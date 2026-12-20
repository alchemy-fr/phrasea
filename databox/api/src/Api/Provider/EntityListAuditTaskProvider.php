<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\EntityList;
use App\OperationTask\Task\AuditEntityListTask;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The state of an audit of the current user queued by AuditEntityListProcessor: {status, output,
 * progress, itemTotal}, output holding the error of a failed audit.
 *
 * @implements ProviderInterface<JsonResponse>
 */
final class EntityListAuditTaskProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $list = DoctrineUtil::findStrict($this->em, EntityList::class, (string) $uriVariables['id'], throw404: true);
        $this->denyAccessUnlessGranted(EntityListVoter::EDIT_VALUES, $list);
        $user = $this->getStrictUser();

        $taskId = (string) $uriVariables['taskId'];
        $task = Uuid::isValid($taskId) ? $this->em->find(OperationTask::class, $taskId) : null;
        if (
            null === $task
            || AuditEntityListTask::NAME !== $task->getTask()
            || ($task->getPayload()['listId'] ?? null) !== $list->getId()
            || $task->getOwnerId() !== $user->getUserIdentifier()
        ) {
            throw new NotFoundHttpException('Audit task not found');
        }

        return new JsonResponse([
            'status' => $task->getStatus(),
            'output' => $task->getOutput(),
            'progress' => $task->getProgress(),
            'itemTotal' => $task->getItemTotal(),
        ]);
    }
}
