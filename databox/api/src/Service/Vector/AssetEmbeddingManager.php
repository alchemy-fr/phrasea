<?php

declare(strict_types=1);

namespace App\Service\Vector;

use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Service\Asset\AssetImageFileResolver;
use App\Service\Asset\FileFetcher;
use App\Service\Image\ImageDownscaler;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AssetEmbeddingManager
{
    /**
     * CLIP works on 224px inputs: sending more than this is useless, and the embedder caps uploads at 2 MB.
     */
    final public const int MAX_IMAGE_SIZE = 1024;
    private const int MAX_UPLOAD_BYTES = 1024 * 1024;

    public function __construct(
        private EntityManagerInterface $em,
        private AssetImageFileResolver $assetImageFileResolver,
        private FileFetcher $fileFetcher,
        private EmbedderClient $embedderClient,
        private ImageDownscaler $imageDownscaler,
    ) {
    }

    /**
     * The embedding is computed from the given rendition or, when it is not an image (a document
     * preview is a PDF, a video preview is a video), from the thumbnail of the asset.
     */
    public function embedAsset(Asset $asset, string $renditionName, bool $force = false): bool
    {
        $existingEmbedding = $this->getAssetEmbedding($asset);
        if (null !== $existingEmbedding && !$force) {
            return false;
        }

        $file = $this->assetImageFileResolver->getImageFile($asset, $renditionName);
        if (null === $file) {
            return false;
        }

        $path = $this->fileFetcher->getFile($file);
        $uploadPath = $this->imageDownscaler->downscale($path, self::MAX_IMAGE_SIZE, self::MAX_UPLOAD_BYTES);
        try {
            $result = $this->embedderClient->embedImageFile($uploadPath);
        } finally {
            if ($uploadPath !== $path) {
                @unlink($uploadPath);
            }
        }

        if (AssetEmbedding::DIMS !== $result['dim']) {
            throw new \UnexpectedValueException(sprintf('The model "%s" of the embedder computes vectors of %d dimensions, %d expected', $result['model'], $result['dim'], AssetEmbedding::DIMS));
        }

        $embedding = $existingEmbedding ?? new AssetEmbedding();
        $embedding->setAsset($asset);
        $embedding->setVector($result['vector']);
        $embedding->setModel($result['model']);

        $this->em->persist($embedding);
        $this->em->flush();

        return true;
    }

    public function getAssetEmbedding(Asset $asset): ?AssetEmbedding
    {
        return $this->em->getRepository(AssetEmbedding::class)
            ->findOneBy(['asset' => $asset->getId()]);
    }
}
