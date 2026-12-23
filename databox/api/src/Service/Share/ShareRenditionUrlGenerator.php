<?php

declare(strict_types=1);

namespace App\Service\Share;

use ApiPlatform\Metadata\UrlGeneratorInterface;
use App\Api\Provider\ShareReadProvider;
use App\Api\Provider\ShareRenditionProvider;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use App\Repository\Core\AssetRenditionRepository;
use App\Security\FileDownloadTokenManager;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The public URLs (permalinks) a share link gives to the renditions of an asset.
 *
 * Absolute URLs: outside a request (e.g. in a worker), the router context comes
 * from DATABOX_API_URL.
 */
final readonly class ShareRenditionUrlGenerator
{
    public function __construct(
        private EntityManagerInterface $em,
        private UrlGeneratorInterface $urlGenerator,
        private AssetPolicyManager $assetPolicyManager,
        private FileDownloadTokenManager $downloadTokenManager,
    ) {
    }

    /**
     * The renditions of the asset the share link delivers, files loaded
     * (same rules as ShareRenditionProvider).
     *
     * @return AssetRendition[]
     */
    public function getSharedRenditions(Share $share, Asset $asset): array
    {
        /** @var AssetRenditionRepository $repository */
        $repository = $this->em->getRepository(AssetRendition::class);
        $renditions = $repository->findAssetRenditions($asset->getId(), [
            AssetRenditionRepository::OPT_WITH_FILE => true,
            AssetRenditionRepository::OPT_EXCLUDE_DEFINITIONS => $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredRenditions(),
        ]);

        return array_values(array_filter(
            $renditions,
            fn (AssetRendition $rendition): bool => ShareReadProvider::isRenditionShared($share, $rendition)
                && self::isServable($rendition->getFile()),
        ));
    }

    /**
     * A share link only redirects to files of the storage: redirecting to an
     * external URL would make the public link of the API an open redirect.
     *
     * @phpstan-assert-if-true File $file
     */
    public static function isServable(?File $file): bool
    {
        return File::STORAGE_S3_MAIN === $file?->getStorage();
    }

    /**
     * The rendition of a definition the share link delivers for one of its assets, null when
     * it delivers none: an asset it no longer delivers, a definition hidden by the asset
     * policies or out of the link (same rules as getSharedRenditions()).
     */
    public function findSharedRendition(Share $share, string $assetId, string $definitionId): ?AssetRendition
    {
        $asset = array_find($share->getDeliverableAssets(), static fn (Asset $asset): bool => $asset->getId() === $assetId);
        if (null === $asset
            || in_array($definitionId, $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredRenditions(), true)) {
            return null;
        }

        $rendition = $this->em->getRepository(AssetRendition::class)->findOneBy([
            'asset' => $asset->getId(),
            'definition' => $definitionId,
        ], [
            'createdAt' => 'DESC',
        ]);

        return null !== $rendition
            && ShareReadProvider::isRenditionShared($share, $rendition)
            && self::isServable($rendition->getFile())
            ? $rendition
            : null;
    }

    /**
     * The link downloading the rendition (see ShareRenditionProvider): a permalink opened by
     * the token of the share, as generateUrl(). A share protected by a password gives no
     * durable link: its download link carries a temporary token instead, which stands for
     * the password.
     */
    public function generateDownloadUrl(Share $share, Asset $asset, RenditionDefinition $definition): string
    {
        return $this->urlGenerator->generate(ShareRenditionProvider::DOWNLOAD_OPERATION, [
            'id' => $share->getId(),
            'asset' => $asset->getId(),
            'rendition' => $definition->getId(),
            ...($share->getHasPassword()
                ? [FileDownloadTokenManager::QUERY_PARAM => $this->downloadTokenManager->createShareToken($share, $asset, $definition)]
                : [ShareAccessManager::TOKEN_PARAM => $share->getToken()]),
        ], UrlGeneratorInterface::ABS_URL);
    }

    public function generateUrl(Share $share, Asset $asset, RenditionDefinition $definition): string
    {
        return $this->urlGenerator->generate(ShareRenditionProvider::DISPLAY_OPERATION, [
            'id' => $share->getId(),
            'asset' => $asset->getId(),
            'rendition' => $definition->getId(),
            'token' => $share->getToken(),
        ], UrlGeneratorInterface::ABS_URL);
    }

    /**
     * @return array<string, string> the URLs of the shared renditions, indexed by definition ID
     */
    public function getRenditionUrls(Share $share, Asset $asset): array
    {
        // A share protected by a password gives no durable link: only its page opens it
        if ($share->getHasPassword()) {
            return [];
        }

        $urls = [];
        foreach ($this->getSharedRenditions($share, $asset) as $rendition) {
            $definition = $rendition->getDefinition();
            $urls[$definition->getId()] ??= $this->generateUrl($share, $asset, $definition);
        }

        return $urls;
    }
}
