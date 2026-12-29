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
use App\Entity\Core\Workspace;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\CollectionVoter;
use App\Security\Voter\FileVoter;
use App\Service\Asset\AssetCopier;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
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
        private readonly AssetPolicyManager $assetPolicyManager,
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
        $destWorkspaceId = $dest instanceof Workspace ? $dest->getId() : $dest->getWorkspaceId();

        $options = [];
        if ($data->withAttributes) {
            $options[AssetCopier::OPT_WITH_ATTRIBUTES] = true;
        }

        // Every asset is checked before any is copied: a refusal leaves nothing half done.
        $messages = [];
        foreach ($assets as $asset) {
            $this->denyAccessUnlessGranted(AbstractVoter::READ, $asset);
            $symlink = $data->byReference && $this->isGranted(AbstractVoter::EDIT, $asset);

            // A copy is a new asset of the user holding the same source file: reading the asset is not
            // enough, its content must be theirs to get. A reference (same workspace only, see
            // AssetCopyHandler) adds the asset itself to the collection, with its rights.
            $source = $asset->getSource();
            if (null !== $source && !($symlink && $destWorkspaceId === $asset->getWorkspaceId())) {
                $this->denyAccessUnlessGranted(FileVoter::READ_CONTENT, $source);
            }

            // The asset policies hide renditions and attributes of an asset by its reference collection,
            // which the copy does not share: what they hide from the user is left out of the copy.
            $policyFilter = $this->assetPolicyManager->getPolicyApplicationFilter($asset);
            $hiddenRenditions = $policyFilter->getFilteredRenditions();
            $allowedRenditions = array_values(array_map(fn (RenditionDefinition $def): string => $def->getId(), array_filter(
                $this->renditionManager->getRenditionDefinitions($asset->getWorkspaceId()),
                fn (RenditionDefinition $definition): bool => !in_array($definition->getId(), $hiddenRenditions, true)
                    && $this->isGranted(AbstractVoter::READ, $definition)
            )));

            $assetOptions = $options;
            if ($data->withAttributes && !empty($hiddenAttributes = $policyFilter->getFilteredAttributes())) {
                $assetOptions[AssetCopier::OPT_EXCLUDED_ATTRIBUTE_DEFINITIONS] = array_values($hiddenAttributes);
            }

            $messages[] = new AssetCopy(
                $userId,
                $userGroups,
                $asset->getId(),
                $data->destination,
                $allowedRenditions,
                $symlink,
                $assetOptions,
                $data->getExtraMetadata()
            );
        }

        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }

        return new Response('', 204);
    }
}
