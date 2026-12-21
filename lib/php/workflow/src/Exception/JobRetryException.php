<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Exception;

/**
 * Thrown out of the job message handler so that Messenger redelivers the message,
 * according to the retry strategy of its transport.
 *
 * It must not implement the Messenger RecoverableExceptionInterface: Messenger would retry it forever,
 * ignoring the "max_retries" of the strategy.
 */
final class JobRetryException extends \RuntimeException
{
    public function __construct(
        private readonly string $workflowId,
        private readonly string $jobStateId,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(sprintf('Job state "%s" of workflow "%s" is to be attempted again%s', $jobStateId, $workflowId, null !== $previous ? ': '.$previous->getMessage() : ''), 0, $previous);
    }

    public function getWorkflowId(): string
    {
        return $this->workflowId;
    }

    public function getJobStateId(): string
    {
        return $this->jobStateId;
    }
}
