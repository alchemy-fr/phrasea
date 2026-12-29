<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\MoveAssetInput;
use App\Consumer\Handler\Asset\AssetMove;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\CollectionVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<MoveAssetInput, Response>
 */
class MoveAssetProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
        private readonly IriConverterInterface $iriConverter,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    /**
     * @param MoveAssetInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);
        $assets = $assetRepository->findByIds($data->ids);
        $this->attributeFilterChecker->preloadForCurrentUser($assets);

        $dest = $this->iriConverter->getResourceFromIri($data->destination);
        $this->denyAccessUnlessGranted(CollectionVoter::ASSET_CREATE, $dest);

        $workspaceId = match (true) {
            $dest instanceof Collection => $dest->getWorkspaceId(),
            $dest instanceof Workspace => $dest->getId(),
            default => throw new BadRequestHttpException('The destination must be a collection or a workspace'),
        };

        // Validate every asset before moving any: the move is asynchronous.
        // The rights on an asset come from its reference collection: changing it takes the asset out
        // of that collection as a deletion does, and puts it under the rights of the destination.
        foreach ($assets as $asset) {
            $this->denyAccessUnlessGranted(AbstractVoter::DELETE, $asset);

            if ($asset->getWorkspaceId() !== $workspaceId) {
                throw new BadRequestHttpException(sprintf('Asset "%s" cannot be moved to another workspace', $asset->getId()));
            }
        }

        foreach ($assets as $asset) {
            $this->bus->dispatch(new AssetMove($asset->getId(), $data->destination));
        }

        return new Response('', 204);
    }
}
