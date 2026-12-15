<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\PrepareDeleteAssetsInput;
use App\Api\Model\Output\PrepareDeleteAssetsOutput;
use App\Entity\Core\Asset;
use App\Repository\Core\AssetRepository;
use App\Repository\Core\ShareRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;

/**
 * @implements ProcessorInterface<PrepareDeleteAssetsInput, PrepareDeleteAssetsOutput>
 */
class PrepareDeleteAssetProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly ShareRepository $shareRepository,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    /**
     * @param PrepareDeleteAssetsInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): PrepareDeleteAssetsOutput
    {
        $assets = $this->assetRepository->findByIds($data->ids);
        $this->attributeFilterChecker->preloadForCurrentUser($assets);

        // Deleting the selection is denied as soon as one of its assets cannot be deleted
        $canDelete = [] !== $assets;
        $cache = [];
        $collections = [];
        foreach ($assets as $asset) {
            $this->denyAccessUnlessGranted(AbstractVoter::READ, $asset);
            if ($canDelete && !$this->isGranted(AbstractVoter::DELETE, $asset)) {
                $canDelete = false;
            }
            foreach ($asset->getCollections() as $assetCollection) {
                $c = $assetCollection->getCollection();
                $cId = $c->getId();
                if ($cId !== $assetCollection->getAsset()->getReferenceCollectionId()) {
                    if ($cache[$cId] ?? ($cache[$cId] = $this->security->isGranted(AbstractVoter::EDIT, $c))) {
                        $collections[$cId] = $c;
                    }
                }
            }
        }

        $assetIds = array_map(static fn (Asset $asset): string => $asset->getId(), $assets);
        $shareCount = [] !== $assetIds ? $this->shareRepository->getShareCount($assetIds) : 0;

        return new PrepareDeleteAssetsOutput($canDelete, array_values($collections), $shareCount);
    }
}
