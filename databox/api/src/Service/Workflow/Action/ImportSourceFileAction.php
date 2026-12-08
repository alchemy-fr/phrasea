<?php

declare(strict_types=1);

namespace App\Service\Workflow\Action;

use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\State\JobState;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Integration\IfActionInterface;
use App\Service\Asset\Exception\FileImportRefusedException;
use App\Service\Asset\Exception\RemoteFileNotFoundException;
use App\Service\Asset\FileImporter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Import the asset source file before any integration processes it.
 * The job is only part of the ingest runs triggered while the source was to be
 * imported (see IntegrationWorkflowRepository), and skipped when there is nothing
 * left to import by the time it runs.
 */
readonly class ImportSourceFileAction implements IfActionInterface
{
    /**
     * ID of the job in config/workflows/asset-ingest.yaml.
     */
    final public const string JOB_ID = 'import_source';

    public function __construct(
        private FileImporter $fileImporter,
        private EntityManagerInterface $em,
    ) {
    }

    public function evaluateIf(JobExecutionContext $context): bool
    {
        if (true !== $this->em->find(Asset::class, $context->getInputs()['assetId'])
            ?->getSource()
            ?->isImportPending()) {
            $context->setSkipReason('No source file import pending');

            return false;
        }

        return true;
    }

    public function handle(RunContext $context): void
    {
        $asset = $this->em->find(Asset::class, $context->getInputs()['assetId']);
        $source = $asset?->getSource();
        if (null === $source || !$source->isImportPending()) {
            return;
        }

        try {
            $this->fileImporter->importFile($source);
        } catch (FileImportRefusedException $e) {
            // The file is rejected: the integrations depending on this job never run
            $asset->setStatus(AssetStatusEnum::Quarantined);
            $this->em->persist($asset);
            $this->em->flush();
            $context->setOutput('refusal', $e->getMessage());
            $context->setEndStatus(JobState::STATUS_FAILURE);
        } catch (RemoteFileNotFoundException $e) {
            // Nothing to analyze: the integrations depending on this job never run
            $context->setOutput('error', $e->getMessage());
            $context->setEndStatus(JobState::STATUS_FAILURE);
        }
    }
}
