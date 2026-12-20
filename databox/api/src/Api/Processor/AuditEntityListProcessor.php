<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\EntityList;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\Task\AuditEntityListTask;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Security\IntegrationUser;
use App\Security\Voter\AttributeDefinitionVoter;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Queues an audit of the list for the current user (see AuditEntityListTask), or answers the one
 * of theirs still running on it: {taskId}, to follow with EntityListAuditTaskProvider.
 *
 * @implements ProcessorInterface<mixed, JsonResponse>
 */
final class AuditEntityListProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    /**
     * A task still running after this delay is deemed lost (e.g. its worker died): a new audit may start.
     */
    private const string RUNNING_TASK_MAX_AGE = '-6 hours';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OperationTaskManager $taskManager,
        private readonly AttributeDefinitionRepository $attributeDefinitionRepository,
    ) {
    }

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $list = DoctrineUtil::findStrict($this->em, EntityList::class, (string) $uriVariables['id'], throw404: true);
        $this->denyAccessUnlessGranted(EntityListVoter::EDIT_VALUES, $list);

        $user = $this->getStrictUser();
        if ($user instanceof IntegrationUser) {
            // The counts would cover the assets of the integration owner, which the key holder may not see
            throw new BadRequestHttpException('The audit is not available to an integration key');
        }

        $task = $this->findRunningTask($list->getId(), $user)
            ?? $this->taskManager->createTask($user, AuditEntityListTask::NAME, [
                'listId' => $list->getId(),
                'userId' => $user->getId(),
                'groupIds' => array_values($user->getGroups()),
                // Only the values the user may read count, as in GET /attribute-entities?usage=1
                'definitionIds' => array_values(array_map(
                    static fn (AttributeDefinition $d): string => $d->getId(),
                    array_filter(
                        $this->attributeDefinitionRepository->getWorkspaceDefinitionOfEntity($list->getWorkspaceId(), $list->getId()),
                        fn (AttributeDefinition $d): bool => $this->isGranted(AttributeDefinitionVoter::VIEW_ATTRIBUTES, $d),
                    ),
                )),
            ]);

        return new JsonResponse(['taskId' => $task->getId()], Response::HTTP_ACCEPTED);
    }

    private function findRunningTask(string $listId, JwtUser $user): ?OperationTask
    {
        /** @var OperationTask[] $tasks */
        $tasks = $this->em->createQueryBuilder()
            ->select('t')
            ->from(OperationTask::class, 't')
            ->andWhere('t.task = :task')
            ->andWhere('t.ownerId = :owner')
            ->andWhere('t.status IN (:statuses)')
            ->andWhere('t.createdAt > :since')
            ->setParameter('task', AuditEntityListTask::NAME)
            ->setParameter('owner', $user->getUserIdentifier())
            ->setParameter('statuses', [OperationTask::STATUS_PENDING, OperationTask::STATUS_IN_PROGRESS])
            ->setParameter('since', new \DateTimeImmutable(self::RUNNING_TASK_MAX_AGE))
            ->addOrderBy('t.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        foreach ($tasks as $task) {
            if (($task->getPayload()['listId'] ?? null) === $listId) {
                return $task;
            }
        }

        return null;
    }
}
