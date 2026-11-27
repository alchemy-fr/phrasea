<?php

declare(strict_types=1);

namespace App\Service\Asset;

use Alchemy\StorageBundle\Util\FileUtil;
use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Model\AssetTypeEnum;
use App\Service\Storage\RenditionManager;

/**
 * Finds the image showing an asset, for the processing that reads pixels (embeddings, LLM…).
 */
final readonly class AssetImageFileResolver
{
    public function __construct(
        private RenditionManager $renditionManager,
    ) {
    }

    /**
     * The file of the given rendition or, when it is not an image (a document preview is a PDF,
     * a video preview is a video) or not built, the thumbnail of the asset.
     *
     * @param string|null $renditionName name or ID of the rendition definition, null for the thumbnail
     */
    public function getImageFile(Asset $asset, ?string $renditionName): ?File
    {
        $renditions = [
            ...(null !== $renditionName && '' !== $renditionName ? [$renditionName] : []),
            ...$this->getFallbackRenditionDefinitionIds($asset->getWorkspaceId()),
        ];
        foreach (array_unique($renditions) as $rendition) {
            $file = $this->renditionManager->getAssetRenditionByName($asset->getId(), $rendition)?->getFile();
            if (null !== $file && FileUtil::isImageType($file->getType())) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @return string[] IDs of the thumbnail rendition definitions, the fallback when the configured
     *                  rendition is not an image
     */
    public function getFallbackRenditionDefinitionIds(string $workspaceId): array
    {
        return array_values(array_map(
            static fn (RenditionDefinition $definition): string => $definition->getId(),
            // A story-only thumbnail (contact sheet) shows the story items, not the asset content
            array_filter(
                $this->renditionManager->getRenditionDefinitionsUsedAs('thumbnail', $workspaceId),
                static fn (RenditionDefinition $definition): bool => $definition->isForTarget(AssetTypeEnum::Asset),
            ),
        ));
    }
}
