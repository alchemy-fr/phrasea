<?php

declare(strict_types=1);

namespace App\Service\Asset;

use ApiPlatform\Metadata\UrlGeneratorInterface;
use App\Api\Provider\AssetFileVersionDownloadProvider;
use App\Api\Provider\RenditionDownloadProvider;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Security\FileDownloadTokenManager;
use App\Service\Asset\Attribute\AssetNameResolver;

/**
 * The download links of the API handed out to the current user (see FileDownloadResponder).
 *
 * The callers check that the user may read the file: a link is its own authorization.
 */
final readonly class FileDownloadUrlGenerator
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private FileDownloadTokenManager $tokenManager,
        private AssetNameResolver $assetNameResolver,
    ) {
    }

    /**
     * Null when the file of the rendition is not served.
     */
    public function generateRenditionUrl(AssetRendition $rendition): ?string
    {
        if (!FileDownloadResponder::isServed($rendition->getFile())) {
            return null;
        }

        return $this->urlGenerator->generate(RenditionDownloadProvider::OPERATION, [
            'id' => $rendition->getId(),
            FileDownloadTokenManager::QUERY_PARAM => $this->tokenManager->createRenditionToken(
                $rendition,
                $this->assetNameResolver->resolveNameAsString($rendition->getAsset()),
            ),
        ], UrlGeneratorInterface::ABS_URL);
    }

    /**
     * Null when the file of the version is not served.
     */
    public function generateFileVersionUrl(AssetFileVersion $version): ?string
    {
        $asset = $version->getAsset();
        if (null === $asset || !FileDownloadResponder::isServed($version->getFile())) {
            return null;
        }

        return $this->urlGenerator->generate(AssetFileVersionDownloadProvider::OPERATION, [
            'id' => $version->getId(),
            FileDownloadTokenManager::QUERY_PARAM => $this->tokenManager->createFileVersionToken(
                $version,
                $this->assetNameResolver->resolveNameAsString($asset),
            ),
        ], UrlGeneratorInterface::ABS_URL);
    }
}
