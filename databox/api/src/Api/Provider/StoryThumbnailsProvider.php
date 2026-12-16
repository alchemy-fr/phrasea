<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Model\Output\StoryThumbnailsOutput;
use App\Elasticsearch\AssetSearch;
use App\Entity\Core\Asset;
use App\Repository\Core\AssetRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\FileUrlResolver;
use App\Service\Asset\StoryRenditionPreference;
use App\Service\Storage\RenditionManager;

/**
 * @implements ProviderInterface<StoryThumbnailsOutput>
 */
class StoryThumbnailsProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AssetSearch $assetSearch,
        private readonly RenditionManager $renditionManager,
        private readonly FileUrlResolver $fileUrlResolver,
        private readonly AssetRepository $assetRepository,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $storyAsset = $this->assetRepository->find((string) $uriVariables['id']);
        if (!$storyAsset instanceof Asset) {
            return null;
        }
        $this->denyAccessUnlessGranted(AbstractVoter::READ, $storyAsset);
        if (null === $storyAsset->getStoryCollection()) {
            return null;
        }

        $user = $this->security->getUser();
        $userId = $user instanceof JwtUser ? $user->getId() : null;
        $groupIds = $user instanceof JwtUser ? $user->getGroups() : [];

        [$result] = $this->assetSearch->search($userId, $groupIds, [
            'story' => $storyAsset->getId(),
        ], withTotal: false);
        $thumbnails = [];
        foreach ($result as $asset) {
            $renditions = StoryRenditionPreference::sort($asset, 'thumbnail', $this->renditionManager->getAssetRenditionsUsedAs('thumbnail', $asset->getId()));
            foreach ($renditions as $rendition) {
                if (str_starts_with($rendition->getFile()?->getType() ?? '', 'image/')) {
                    if ($this->isGranted(AbstractVoter::READ, $rendition)
                        && null !== $url = $this->fileUrlResolver->resolveUrl($rendition->getFile())) {
                        $thumbnails[] = $url;
                        break;
                    }
                }
            }
        }

        return new StoryThumbnailsOutput($thumbnails);
    }
}
