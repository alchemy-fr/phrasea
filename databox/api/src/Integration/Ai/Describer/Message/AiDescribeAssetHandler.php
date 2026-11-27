<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Message;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Entity\Core\Asset;
use App\Integration\Ai\Describer\AiDescriberIntegration;
use App\Integration\Ai\Describer\AssetDescriber;
use App\Integration\Message\AbstractFileActionMessageHandler;
use App\Integration\PusherTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class AiDescribeAssetHandler extends AbstractFileActionMessageHandler
{
    use PusherTrait;

    public function __construct(
        private readonly AssetDescriber $assetDescriber,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AiDescribeAsset $message): void
    {
        $file = $this->getFile($message);
        $config = $this->getConfig($message);
        $asset = DoctrineUtil::findStrict($this->entityManager, Asset::class, $message->getAssetId());

        $this->assetDescriber->describe($asset, $config, $file);

        $this->triggerFilePush(AiDescriberIntegration::getName(), $file, [], direct: true);
    }
}
