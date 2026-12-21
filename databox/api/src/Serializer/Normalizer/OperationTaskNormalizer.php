<?php

namespace App\Serializer\Normalizer;

use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use ApiPlatform\Metadata\CollectionOperationInterface;
use App\Api\Mapper\Output\UserOutputTrait;
use App\Entity\Admin\OperationTask;
use App\Entity\Workflow\WorkflowState;
use App\OperationTask\Task\IngestWorkspaceAssetsTask;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\Attribute\Required;

#[AutoconfigureTag('serializer.normalizer', ['priority' => 1042])]
#[Autoconfigure(public: true)]
class OperationTaskNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;
    use UserOutputTrait;

    private const string ALREADY_CALLED = self::class.'_AC';

    private const array WORKFLOW_STATUSES = [
        'started' => ModelWorkflowState::STATUS_STARTED,
        'success' => ModelWorkflowState::STATUS_SUCCESS,
        'failure' => ModelWorkflowState::STATUS_FAILURE,
        'cancelled' => ModelWorkflowState::STATUS_CANCELLED,
    ];

    private EntityManagerInterface $em;

    #[Required]
    public function setEntityManager(EntityManagerInterface $em): void
    {
        $this->em = $em;
    }

    /**
     * @param OperationTask $data
     */
    public function normalize(mixed $data, $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $context[self::ALREADY_CALLED] = true;

        $data->owner = $this->transformUser($data->getOwnerId());

        // Never in the list of the tasks: one query per task
        if (IngestWorkspaceAssetsTask::NAME === $data->getTask()
            && !(($context['root_operation'] ?? $context['operation'] ?? null) instanceof CollectionOperationInterface)) {
            $data->workflowCounts = $this->countWorkflows($data->getId());
        }

        return $this->normalizer->normalize($data, $format, $context);
    }

    /**
     * @return array<string, int> status name => number of workflows started by the task
     */
    private function countWorkflows(string $taskId): array
    {
        // COUNT on an indexed column: answered by the index alone
        $rows = $this->em->createQueryBuilder()
            ->select('w.status AS status', 'COUNT(w.status) AS total')
            ->from(WorkflowState::class, 'w')
            ->andWhere('w.operationTaskId = :task')
            ->setParameter('task', $taskId)
            ->groupBy('w.status')
            ->getQuery()
            ->getScalarResult();

        $byStatus = array_column($rows, 'total', 'status');
        $counts = [];
        foreach (self::WORKFLOW_STATUSES as $name => $status) {
            $counts[$name] = (int) ($byStatus[$status] ?? 0);
        }

        return $counts;
    }

    public function supportsNormalization($data, $format = null, array $context = []): bool
    {
        if (isset($context[self::ALREADY_CALLED])) {
            return false;
        }

        return $data instanceof OperationTask;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            OperationTask::class => false,
        ];
    }
}
