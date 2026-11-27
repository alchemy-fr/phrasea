<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use App\Entity\Core\Asset;
use App\Integration\AbstractIntegrationAction;
use App\Integration\IfActionInterface;

final class AiDescribeAction extends AbstractIntegrationAction implements IfActionInterface
{
    public function __construct(
        private readonly AssetDescriber $assetDescriber,
    ) {
    }

    protected function doHandle(RunContext $context): void
    {
        $asset = $this->getAsset($context);
        if (null !== $this->getSkipReason($asset)) {
            return;
        }

        $this->assetDescriber->describe($asset, $this->getIntegrationConfig($context));
    }

    #[\Override]
    protected function getSkipReason(Asset $asset): ?string
    {
        return null === $asset->getSource() ? self::SKIP_NO_SOURCE : null;
    }

    #[\Override]
    protected function getJobSkipReason(Asset $asset, JobExecutionContext $context): ?string
    {
        if (null !== $reason = $this->getSkipReason($asset)) {
            return $reason;
        }

        if ([] === $this->assetDescriber->getTargets($asset, $this->getIntegrationConfig($context))) {
            return 'No attribute to describe: set an AI prompt on the attributes to fill';
        }

        return null;
    }
}
