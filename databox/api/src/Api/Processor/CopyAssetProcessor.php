<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\CopyAssetInput;
use App\Consumer\Handler\Asset\AssetCopy;
use App\Entity\Core\Asset;
use App\Entity\Core\RenditionDefinition;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\CollectionVoter;
use App\Service\Asset\AssetCopier;
use App\Service\Storage\RenditionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<CopyAssetInput, Response>
 */
class CopyAssetProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;
    use WithOwnerIdProcessorTrait;

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
        private readonly IriConverterInterface $iriConverter,
        private readonly RenditionManager $renditionManager,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    /**
     * @param CopyAssetInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $user = $this->getUser();
        $userId = $user instanceof JwtUser ? $user->getId() : $data->getOwnerId();
        $userGroups = $user instanceof JwtUser ? $user->getGroups() : [];

        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);
        $assets = $assetRepository->findByIds($data->ids);
        $this->attributeFilterChecker->preloadForCurrentUser($assets);

        $dest = $this->iriConverter->getResourceFromIri($data->destination);
        $this->denyAccessUnlessGranted(CollectionVoter::ASSET_CREATE, $dest);

        $options = [];
        if ($data->withAttributes) {
            $options[AssetCopier::OPT_WITH_ATTRIBUTES] = true;
        }

        foreach ($assets as $asset) {
            $this->denyAccessUnlessGranted(AbstractVoter::READ, $asset);
            $symlink = $data->byReference && $this->isGranted(AbstractVoter::EDIT, $asset);

            $allowedRenditions = array_map(fn (RenditionDefinition $def): string => $def->getId(), array_filter(
                $this->renditionManager->getRenditionDefinitions($asset->getWorkspaceId()),
                fn (RenditionDefinition $definition): bool => $this->isGranted(AbstractVoter::READ, $definition)
            ));

            $this->bus->dispatch(new AssetCopy(
                $userId,
                $userGroups,
                $asset->getId(),
                $data->destination,
                $allowedRenditions,
                $symlink,
                $options,
                $data->getExtraMetadata()
            ));
        }

        return new Response('', 204);
    }
}
