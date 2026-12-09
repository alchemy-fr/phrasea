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

        $this->bus->dispatch(new AssetsRestore($data->ids));

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
