<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\AssetsRestoreInput;
use App\Consumer\Handler\Asset\AssetsRestore;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetDeletionScheduler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<AssetsRestoreInput, Response>
 */
class AssetsRestoreProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly MessageBusInterface $bus,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    /**
     * @param AssetsRestoreInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $assets = [...DoctrineUtil::iterateIds($this->assetRepository, $data->ids)];
        $this->attributeFilterChecker->preloadForCurrentUser($assets);
        foreach ($assets as $asset) {
            $this->denyAccessUnlessGranted(AbstractVoter::DELETE, $asset);
        }

        // Light messages of p2, like the deletions: small batches end within its timeout
        foreach (array_chunk($data->ids, AssetDeletionScheduler::BATCH_SIZE) as $batch) {
            $this->bus->dispatch(new AssetsRestore($batch));
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
