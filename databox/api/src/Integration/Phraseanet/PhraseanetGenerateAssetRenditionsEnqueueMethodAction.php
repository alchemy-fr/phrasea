<?php

declare(strict_types=1);

namespace App\Integration\Phraseanet;

use Alchemy\Workflow\Executor\RunContext;
use App\Entity\Core\Asset;
use App\Integration\AbstractIntegrationAction;
use App\Integration\IfActionInterface;
use App\Service\Workflow\Action\AcceptFileAction;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

final class PhraseanetGenerateAssetRenditionsEnqueueMethodAction extends AbstractIntegrationAction implements IfActionInterface
{
    public function __construct(
        private readonly PhraseanetApiClientFactory $clientFactory,
        private readonly PhraseanetTokenManager $tokenManager,
        private readonly LoggerInterface $logger,
        private readonly string $databoxBaseUrl,
    ) {
    }

    public function doHandle(RunContext $context): void
    {
        $config = $this->getIntegrationConfig($context);
        $asset = $this->getAsset($context);
        $workflowId = $context->getJobState()->getWorkflowId();

        $data = [
            'assets' => [$asset->getId()],
            'publisher' => $asset->getOwnerId(),
            'commit_id' => $asset->getId(),
            'token' => $this->tokenManager->createToken($asset->getId(), $workflowId),
            'base_url' => $this->databoxBaseUrl.'/integrations/phraseanet/'.$config->getIntegrationId().'/workflows/'.$workflowId.'/',
            'formData' => [
                AcceptFileAction::COLLECTION_DESTINATION => $config['collectionId'],
            ],
        ];

        $client = $this->clientFactory->create(
            $config['baseUrl'],
            $config['token']
        );

        try {
            $client->request('POST', '/api/v1/upload/enqueue/', [
                'json' => $data,
            ])->getHeaders();
        } catch (ClientExceptionInterface $e) {
            $this->logger->debug('Payload sent before error: '.json_encode($data, JSON_THROW_ON_ERROR));
            $this->logger->debug('Response: '.json_encode($e->getResponse()->getContent(false), JSON_THROW_ON_ERROR));

            throw $e;
        }
    }

    #[\Override]
    protected function getSkipReason(Asset $asset): ?string
    {
        return null === $asset->getSource() ? self::SKIP_NO_SOURCE : null;
    }
}
