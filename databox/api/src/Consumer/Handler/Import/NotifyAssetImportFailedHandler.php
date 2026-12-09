<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Import;

use Alchemy\NotifierBundle\Manager\NotifierManager;
use App\Entity\Core\AssetImport;
use App\Model\AssetImportStatusEnum;
use App\Service\Import\Profile\ImportProfileProvider;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Tells the owner of an import, and the addresses of the import profile of its integration,
 * that it failed or has failed entries.
 */
#[AsMessageHandler]
final readonly class NotifyAssetImportFailedHandler
{
    public const string TOPIC = 'asset_import:failed';

    public function __construct(
        private EntityManagerInterface $em,
        private NotifierManager $notifierManager,
        private ImportProfileProvider $profileProvider,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(NotifyAssetImportFailed $message): void
    {
        $import = $this->em->find(AssetImport::class, $message->importId);
        if (!$import instanceof AssetImport) {
            return;
        }

        $workspace = $import->getWorkspace();
        $integration = $import->getIntegration();
        $params = [
            'importId' => $import->getId(),
            'workspaceId' => $workspace->getId(),
            'workspaceName' => $workspace->getName(),
            'name' => $import->getOriginalName() ?? $import->getId(),
            'integrationName' => null !== $integration ? ($integration->getName() ?? $integration->getIntegration()) : null,
            'status' => AssetImportStatusEnum::Failed === $import->getStatus() ? 'failed' : 'completed',
            'created' => $import->getCreated(),
            'skipped' => $import->getSkipped(),
            'failed' => $import->getFailed(),
            'total' => $import->getTotal(),
            'error' => $import->getError(),
            'url' => sprintf('/workspaces/%s/manage/imports', $workspace->getId()),
        ];

        $ownerId = $import->getOwnerId();
        // The notifier keys its subscribers by user UUID: any other owner id cannot be notified
        if (null !== $ownerId && Uuid::isValid($ownerId)) {
            $this->notifierManager->notifyUser($ownerId, self::TOPIC, $params);
        }

        try {
            $emails = $this->profileProvider->getProfile($import)->notifyEmails ?? [];
        } catch (\Throwable $e) {
            // An integration whose configuration is no longer valid: its owner is told anyway
            $this->logger->warning(sprintf('Asset import "%s": cannot read the import profile: %s', $import->getId(), $e->getMessage()), [
                'exception' => $e,
            ]);
            $emails = [];
        }

        foreach (array_unique($emails) as $email) {
            $this->notifierManager->notifyEmail($email, self::TOPIC, $params);
        }
    }
}
