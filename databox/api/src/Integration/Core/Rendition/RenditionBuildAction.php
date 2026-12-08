<?php

declare(strict_types=1);

namespace App\Integration\Core\Rendition;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Integration\AbstractIntegrationAction;
use App\Integration\IfActionInterface;
use App\Service\Asset\FileFetcher;
use App\Service\Asset\RenditionBuilder;
use App\Service\Waveform\FileWaveformManager;
use Psr\Log\LoggerInterface;

final class RenditionBuildAction extends AbstractIntegrationAction implements IfActionInterface
{
    final public const string JOB_ID = 'build';

    private const string SKIP_NOT_A_STORY = 'Asset is not a story';
    final public const string SKIP_DEFINITION_DISABLED = 'Rendition definition is disabled after errors';

    public function __construct(
        private readonly RenditionBuilder $renditionBuilder,
        private readonly FileFetcher $fileFetcher,
        private readonly FileWaveformManager $fileWaveformManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[\Override]
    protected function getJobSkipReason(Asset $asset, JobExecutionContext $context): ?string
    {
        $definitionId = $context->getInputs()['definition'] ?? null;
        $renditionDefinition = null !== $definitionId ? $this->em->find(RenditionDefinition::class, $definitionId) : null;
        // The job stays in the workflow: the jobs of the child definitions need it
        if ($renditionDefinition instanceof RenditionDefinition && !$renditionDefinition->isEnabled()) {
            return self::SKIP_DEFINITION_DISABLED;
        }

        if ($renditionDefinition instanceof RenditionDefinition && $this->renditionBuilder->isGenerateDefinition($renditionDefinition)) {
            // Built from the story items renditions, not from the asset source
            return $asset->isStory() ? null : self::SKIP_NOT_A_STORY;
        }

        return $this->getSkipReason($asset);
    }

    #[\Override]
    protected function getSkipReason(Asset $asset): ?string
    {
        $source = $asset->getSource();
        if (null === $source) {
            return self::SKIP_NO_SOURCE;
        }

        // Renditions are derived from the source content: a private remote source
        // (FileSourceInput::isPrivate) cannot be downloaded, skip the job.
        return $this->fileFetcher->isFetchable($source) ? null : self::SKIP_PRIVATE_SOURCE;
    }

    /**
     * A build error is counted against the rendition definition, not against the integration:
     * a misconfigured definition must not stop the other renditions of the workspace.
     */
    #[\Override]
    protected function handleException(\Throwable $e, RunContext $context): void
    {
        $definitionId = $context->getInputs()['definition'] ?? null;
        $renditionDefinition = null !== $definitionId ? $this->em->find(RenditionDefinition::class, $definitionId) : null;
        if (self::isDisablingError($e) && $renditionDefinition instanceof RenditionDefinition) {
            $this->notifyEntityError(
                $renditionDefinition,
                sprintf('Rendition "%s" error', $renditionDefinition->getName()),
                $e,
            );

            throw $e;
        }

        parent::handleException($e, $context);
    }

    public function doHandle(RunContext $context): void
    {
        $force = $context->getInputs()['rerun'] ?? false;
        $asset = $this->getAsset($context);
        $inputs = $context->getInputs();
        $renditionDefinition = DoctrineUtil::findStrict($this->em, RenditionDefinition::class, $inputs['definition']);

        $this->renditionBuilder->buildRendition(
            $renditionDefinition,
            $asset,
            $force,
            withRenditionFile: fn (File $file) => $this->computeWaveform($asset, $renditionDefinition, $file, $force),
        );
    }

    /**
     * The players read an audio asset from its renditions: the file of each audio rendition gets
     * its waveform, the source too when a rendition picks it as is. Computed from the built file
     * while it is still on the local disk.
     */
    private function computeWaveform(Asset $asset, RenditionDefinition $renditionDefinition, File $file, bool $force): void
    {
        try {
            $this->fileWaveformManager->compute($file, $force);
        } catch (\Throwable $e) {
            // Not essential: the rendition is built, the players decode a small file themselves
            $this->logger->warning(sprintf('Waveform of the rendition "%s" of asset "%s" not computed: %s', $renditionDefinition->getName(), $asset->getId(), $e->getMessage()), [
                'exception' => $e,
            ]);
        }
    }
}
