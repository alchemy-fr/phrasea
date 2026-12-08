<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance\Message;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Entity\Core\Asset;
use App\Integration\Ai\BrandCompliance\AiBrandComplianceIntegration;
use App\Integration\Ai\BrandCompliance\BrandComplianceChecker;
use App\Integration\Message\AbstractFileActionMessageHandler;
use App\Integration\PusherTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class BrandComplianceCheckAssetHandler extends AbstractFileActionMessageHandler
{
    use PusherTrait;

    public function __construct(
        private readonly BrandComplianceChecker $checker,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(BrandComplianceCheckAsset $message): void
    {
        $file = $this->getFile($message);
        $config = $this->getConfig($message);
        $asset = DoctrineUtil::findStrict($this->entityManager, Asset::class, $message->getAssetId());

        $this->checker->check($asset, $config, $file);

        $this->triggerFilePush(AiBrandComplianceIntegration::getName(), $file, [], direct: true);
    }
}
