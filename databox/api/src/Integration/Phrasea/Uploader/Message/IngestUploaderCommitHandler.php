<?php

declare(strict_types=1);

namespace App\Integration\Phrasea\Uploader\Message;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\Workflow\WorkflowOrchestrator;
use App\Attribute\AttributeDataImporter;
use App\Automation\UserContextSwitcher;
use App\Border\UploaderClient;
use App\Border\UploaderOrigins;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationManager;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetManager;
use App\Service\Workflow\Action\AcceptFileAction;
use App\Service\Workflow\Event\IncomingUploaderFileWorkflowEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class IngestUploaderCommitHandler
{
    public function __construct(
        private UploaderClient $uploaderClient,
        private UploaderOrigins $uploaderOrigins,
        private IntegrationManager $integrationManager,
        private WorkflowOrchestrator $workflowOrchestrator,
        private AssetManager $assetManager,
        private EntityManagerInterface $em,
        private AttributeDataImporter $attributeDataImporter,
        private UserContextSwitcher $userContextSwitcher,
        private Security $security,
    ) {
    }

    public function __invoke(IngestUploaderCommit $message): void
    {
        $workspaceIntegration = $this->integrationManager->loadIntegration($message->integrationId);
        $config = $this->integrationManager->getIntegrationConfiguration($workspaceIntegration);

        $commit = $this->uploaderClient->getCommit(
            $config['baseUrl'],
            $message->commitId,
            $message->token,
        );

        if ($this->uploaderOrigins->isUploaderApi((string) $config['baseUrl'])) {
            // The uploading user, as told by the Uploader of this instance, which shares its
            // identity provider: it acts only within its own permissions
            $userId = $commit['userId'] ?? null;
            if (!is_string($userId) || '' === $userId) {
                throw new \InvalidArgumentException(sprintf('Missing user of the Uploader commit "%s"', $message->commitId));
            }
        } else {
            // Another Uploader is the choice of whoever edits the integration and could name any
            // user: what it sends is uploaded by the owner of the integration
            $userId = $workspaceIntegration->getOwnerId()
                ?? throw new \InvalidArgumentException(sprintf('The integration "%s" has no owner to upload as', $workspaceIntegration->getId()));
        }

        $formData = $commit['formData'] ?? [];
        $formLocale = $commit['formLocale'] ?? null;
        $storyAsset = null;
        if ($formData[AttributeDataImporter::BUILT_IN_ATTRIBUTE_PREFIX.'is_story'] ?? false) {
            $storyAsset = $this->createStory($userId, $formData, $formLocale, $config);
        }

        foreach ($commit['assets'] as $asset) {
            $assetId = is_array($asset) ? $asset['id'] : $asset;
            $this->workflowOrchestrator->dispatchEvent(IncomingUploaderFileWorkflowEvent::createEvent(
                $config['baseUrl'],
                str_replace('/assets/', '', $assetId),
                $userId,
                $message->token,
                $config['collectionId'] ?? null,
                $config->getWorkspaceId(),
                $storyAsset?->getStoryCollection()->getId() ?? null
            ));
        }
    }

    /**
     * @param array<string, mixed> $formData
     */
    private function createStory(string $userId, array $formData, ?string $formLocale, IntegrationConfig $config): Asset
    {
        $workspace = null;
        if (null !== $config->getWorkspaceId()) {
            $workspace = DoctrineUtil::findStrict($this->em, Workspace::class, $config->getWorkspaceId());
        }

        $collection = null;
        $collectionId = $formData[AcceptFileAction::COLLECTION_DESTINATION] ?? $config['collectionId'] ?? null;
        if ($collectionId) {
            $collection = DoctrineUtil::findStrict($this->em, Collection::class, $collectionId);
            if (null !== $workspace && $collection->getWorkspaceId() !== $workspace->getId()) {
                throw new \InvalidArgumentException('Collection does not belong to the configured workspace');
            }

            $workspace ??= $collection->getWorkspace();
        }

        if (null === $workspace) {
            throw new \InvalidArgumentException('Missing workspace configuration');
        }

        $storyAsset = new Asset();
        $storyAsset->setOwnerId($userId);
        $storyAsset->setWorkspace($workspace);
        $storyAsset->setReferenceCollection($collection);
        if (!$this->userContextSwitcher->runAs($userId, fn (): bool => $this->security->isGranted(AbstractVoter::CREATE, $storyAsset))) {
            throw new \InvalidArgumentException(sprintf('User "%s" cannot create an asset in %s', $userId, null !== $collection ? sprintf('the collection "%s"', $collection->getId()) : sprintf('the workspace "%s"', $workspace->getId())));
        }
        if (null !== $collection) {
            $storyAsset->addToCollection($collection);
        }
        $this->assetManager->turnIntoStory($storyAsset);

        if (!empty($formData)) {
            $this->attributeDataImporter->importAttributes($storyAsset, $formData, $formLocale);
        }

        $this->em->persist($storyAsset);
        $this->em->flush();

        return $storyAsset;
    }
}
