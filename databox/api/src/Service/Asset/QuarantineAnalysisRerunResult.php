<?php

declare(strict_types=1);

namespace App\Service\Asset;

final readonly class QuarantineAnalysisRerunResult
{
    public function __construct(
        /**
         * Why nothing was rerun, null when the analysis was triggered again.
         */
        public ?string $reason = null,
        /**
         * The ingest workflow whose jobs were rerun (or are still in progress).
         */
        public ?string $workflowId = null,
        /**
         * @var string[]
         */
        public array $jobIds = [],
        /**
         * A new ingest was started instead of rerunning jobs.
         */
        public bool $ingestDispatched = false,
    ) {
    }
}
