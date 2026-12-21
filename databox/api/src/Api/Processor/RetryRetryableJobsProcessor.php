<?php

declare(strict_types=1);

namespace App\Api\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Core\Workspace;
use App\Service\Workflow\RetryableJobsRetrier;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Queues the retry of the jobs of the workspace whose automatic attempts failed with a transient error:
 * {count}, the number of jobs to run again.
 *
 * @implements ProcessorInterface<Workspace, JsonResponse>
 */
final readonly class RetryRetryableJobsProcessor implements ProcessorInterface
{
    public function __construct(
        private RetryableJobsRetrier $retrier,
    ) {
    }

    /**
     * @param Workspace $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        return new JsonResponse([
            'count' => $this->retrier->retry($data),
        ], Response::HTTP_ACCEPTED);
    }
}
