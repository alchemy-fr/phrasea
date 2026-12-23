<?php

declare(strict_types=1);

namespace App\Service\Asset;

use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use Alchemy\StorageBundle\Storage\UrlSigner;
use App\Entity\Core\File;
use App\Util\ContentDispositionUtil;
use App\Util\UrlPattern;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class FileUrlResolver
{
    /**
     * Signed URLs are shared between requests (of every user) for half of their
     * validity at most, so a URL served from the cache stays valid for at least ttl/2.
     */
    private const int CACHE_TTL_DIVIDER = 2;
    private const int MIN_CACHEABLE_TTL = 120;

    /**
     * Default of $maxSharedTtl (seconds): a signed URL is handed to the other
     * users reading the same file for this long at most, whatever its validity.
     * 0 disables the sharing.
     */
    public const int DEFAULT_MAX_SHARED_TTL = 300;

    private readonly CacheInterface $requestCache;

    public function __construct(
        private readonly UrlSigner $urlSigner,
        #[Autowire(service: 'signed_url.cache')]
        private readonly AdapterInterface&CacheInterface $signedUrlCache,
        TemporaryCacheFactory $cacheFactory,
        private readonly int $maxSharedTtl = self::DEFAULT_MAX_SHARED_TTL,
    ) {
        $this->requestCache = $cacheFactory->createCache();
    }

    /**
     * Null for a URL-stored file whose URL is not http(s): such URLs may run
     * code when opened (e.g. "javascript:") and are never handed out.
     */
    public function resolveUrl(File $file): ?string
    {
        return match ($file->getStorage()) {
            File::STORAGE_S3_MAIN => $this->getSignedUrl($file->getPath(), $file->getType()),
            File::STORAGE_URL => UrlPattern::isHttpUrl($file->getPath()) ? $file->getPath() : null,
            default => throw new \RuntimeException(sprintf('Unsupported storage "%s"', $file->getStorage())),
        };
    }

    /**
     * The URL serving the file as an attachment named $filename. Never shared between
     * requests: the name is part of the signature. A URL-stored file follows the rule
     * of resolveUrl(), its name is the one its host gives it.
     */
    public function resolveDownloadUrl(File $file, string $filename): ?string
    {
        return match ($file->getStorage()) {
            File::STORAGE_S3_MAIN => $this->urlSigner->getSignedUrl($file->getPath(), [
                'type' => $file->getType(),
                'download' => true,
                'contentDisposition' => ContentDispositionUtil::make(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
            ]),
            default => $this->resolveUrl($file),
        };
    }

    /**
     * Validity (in seconds) of the signed URLs.
     */
    public function getTtl(): int
    {
        return $this->urlSigner->getTtl();
    }

    /**
     * Resolve the signed URLs of many files at once (one cache round trip)
     * so that the following resolveUrl() calls are served from memory.
     *
     * @param File[] $files
     */
    public function preloadUrls(array $files): void
    {
        $toSign = [];
        foreach ($files as $file) {
            if (File::STORAGE_S3_MAIN === $file->getStorage()) {
                $toSign[$this->getCacheKey($file->getPath(), $file->getType())] = $file;
            }
        }
        if (empty($toSign)) {
            return;
        }

        $cacheTtl = $this->getCacheTtl();
        if (null === $cacheTtl) {
            return;
        }

        $missing = [];
        foreach ($this->signedUrlCache->getItems(array_keys($toSign)) as $key => $item) {
            if ($item->isHit()) {
                $url = $item->get();
                $this->requestCache->get($key, fn (): string => $url);
            } else {
                $missing[$key] = $item;
            }
        }

        foreach ($missing as $key => $item) {
            $url = $this->sign($toSign[$key]->getPath(), $toSign[$key]->getType());
            $item->set($url);
            $item->expiresAfter($cacheTtl);
            $this->signedUrlCache->saveDeferred($item);
            $this->requestCache->get($key, fn (): string => $url);
        }
        if (!empty($missing)) {
            $this->signedUrlCache->commit();
        }
    }

    private function getSignedUrl(string $path, ?string $type): string
    {
        $cacheTtl = $this->getCacheTtl();
        if (null === $cacheTtl) {
            return $this->sign($path, $type);
        }

        $key = $this->getCacheKey($path, $type);

        return $this->requestCache->get(
            $key,
            fn (): string => $this->signedUrlCache->get($key, function (ItemInterface $item) use ($path, $type, $cacheTtl): string {
                $item->expiresAfter($cacheTtl);

                return $this->sign($path, $type);
            })
        );
    }

    /**
     * The response type comes from the known file type: the one stored on the
     * object was declared by the uploading client.
     */
    private function sign(string $path, ?string $type): string
    {
        return $this->urlSigner->getSignedUrl($path, [
            'type' => $type,
            'inline' => true,
        ]);
    }

    private function getCacheTtl(): ?int
    {
        $ttl = $this->urlSigner->getTtl();
        if ($ttl < self::MIN_CACHEABLE_TTL) {
            return null;
        }

        $cacheTtl = min(intdiv($ttl, self::CACHE_TTL_DIVIDER), $this->maxSharedTtl);

        return $cacheTtl > 0 ? $cacheTtl : null;
    }

    private function getCacheKey(string $path, ?string $type): string
    {
        return hash('xxh128', $path."\0".$type);
    }
}
