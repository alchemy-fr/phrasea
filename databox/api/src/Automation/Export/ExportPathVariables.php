<?php

declare(strict_types=1);

namespace App\Automation\Export;

use Alchemy\CoreBundle\Util\StringUtil;
use Alchemy\StorageBundle\Util\FileUtil;
use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Service\Asset\Attribute\AssetNameResolver;

/**
 * The values of the variables of an ExportPathTemplate (VARIABLES) for an exported file.
 */
final readonly class ExportPathVariables
{
    public function __construct(
        private AssetNameResolver $assetNameResolver,
    ) {
    }

    /**
     * The variables of the asset; "collection" and "title" are only resolved when the template uses them.
     *
     * @return array<string, string|null>
     */
    public function getAssetVariables(Asset $asset, string $pathTemplate): array
    {
        $used = ExportPathTemplate::getUsedVariables($pathTemplate);
        $variables = [
            'assetId' => $asset->getId(),
            'workspace' => $asset->getWorkspace()?->getSlug() ?? StringUtil::slugify((string) $asset->getWorkspace()?->getName()),
            'collection' => null,
            'title' => null,
            // The creation date of the asset, not of the run: a retried asset goes to the same place
            'date' => $asset->getCreatedAt()?->format('Y-m-d'),
        ];

        if (in_array('collection', $used, true)) {
            $collectionName = $asset->getReferenceCollection()?->getName();
            $variables['collection'] = null !== $collectionName ? StringUtil::slugify($collectionName) : null;
        }
        if (in_array('title', $used, true)) {
            $title = StringUtil::slugify((string) $this->assetNameResolver->resolveNameAsString($asset));
            $variables['title'] = '' !== $title ? $title : $asset->getId();
        }

        return $variables;
    }

    /**
     * @return array<string, string|null>
     */
    public function getFileVariables(File $file, string $renditionName, Asset $asset): array
    {
        $ext = FileUtil::getExtensionFromType($file->getType()) ?? $file->getExtension();
        $originalName = $file->getOriginalName();
        if (null === $originalName || '' === $originalName) {
            // A rendition file has no name of its own: the name of the source with the rendition extension
            $sourceName = $asset->getSource()?->getOriginalName();
            $baseName = null !== $sourceName && '' !== $sourceName ? pathinfo($sourceName, PATHINFO_FILENAME) : $asset->getId();
            $originalName = $baseName.(null !== $ext && '' !== $ext ? '.'.$ext : '');
        }

        return [
            'rendition' => $renditionName,
            'ext' => $ext,
            'originalName' => $originalName,
        ];
    }
}
