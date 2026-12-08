<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance;

use Alchemy\Workflow\Executor\RunContext;
use App\Entity\Core\Asset;
use App\Integration\AbstractIntegrationAction;
use App\Integration\IfActionInterface;

final class BrandComplianceCheckAction extends AbstractIntegrationAction implements IfActionInterface
{
    public function __construct(
        private readonly BrandComplianceChecker $checker,
    ) {
    }

    protected function doHandle(RunContext $context): void
    {
        $asset = $this->getAsset($context);
        if (null !== $this->getSkipReason($asset)) {
            return;
        }

        $this->checker->check($asset, $this->getIntegrationConfig($context));
    }

    #[\Override]
    protected function getSkipReason(Asset $asset): ?string
    {
        return null === $asset->getSource() ? self::SKIP_NO_SOURCE : null;
    }
}
