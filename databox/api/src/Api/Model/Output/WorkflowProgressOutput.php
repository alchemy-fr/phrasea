<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Progress of a running workflow over the jobs of its definition (WorkflowProgressResolver).
 */
final readonly class WorkflowProgressOutput
{
    /**
     * @param string[] $running
     */
    public function __construct(
        /**
         * Jobs of the run, the disabled ones left out.
         */
        #[Groups(['_'])]
        public int $total,
        /**
         * Jobs over, whatever their outcome (skipped included).
         */
        #[Groups(['_'])]
        public int $done,
        /**
         * Jobs that failed or errored.
         */
        #[Groups(['_'])]
        public int $failed,
        /**
         * Names of the jobs triggered or running.
         */
        #[Groups(['_'])]
        public array $running,
    ) {
    }
}
