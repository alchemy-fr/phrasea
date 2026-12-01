<?php

declare(strict_types=1);

namespace App\Integration\Core\FaceRecognition\Message;

use App\Entity\Core\Asset;
use App\Integration\Core\FaceRecognition\FaceDetectionLock;
use App\Integration\Core\FaceRecognition\FaceRecognitionAnalyzer;
use App\Integration\Core\FaceRecognition\FaceRecognitionIntegration;
use App\Integration\IntegrationManager;
use App\Integration\PusherTrait;
use App\Realtime\RealtimeChannel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FaceRecognitionAnalyzeHandler
{
    use PusherTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IntegrationManager $integrationManager,
        private readonly FaceRecognitionAnalyzer $analyzer,
        private readonly FaceDetectionLock $detectionLock,
    ) {
    }

    public function __invoke(FaceRecognitionAnalyze $message): void
    {
        try {
            $asset = $this->em->find(Asset::class, $message->getAssetId());
            if (!$asset instanceof Asset) {
                return;
            }

            $workspaceIntegration = $this->integrationManager->loadIntegration($message->getIntegrationId());
            if (!$workspaceIntegration->isEnabled()) {
                return;
            }
            $config = $this->integrationManager->getIntegrationConfiguration($workspaceIntegration);

            $this->analyzer->analyze($asset, $config);
        } finally {
            if (null !== $lockKey = $message->getLockKey()) {
                // Released before a retry as well: the detection is no longer shown as pending meanwhile
                $this->detectionLock->release($lockKey);
                // The clients read the status again, even when the analysis wrote nothing
                $this->triggerPush(RealtimeChannel::asset($message->getAssetId()), 'integration:'.FaceRecognitionIntegration::NAME, [
                    'pending' => false,
                ], direct: true);
            }
        }
    }
}
