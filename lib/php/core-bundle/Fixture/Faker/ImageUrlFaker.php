<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Fixture\Faker;

class ImageUrlFaker extends AbstractCachedFaker
{
    private const string BUCKET_URL = 'https://alchemy-phrasea-fixtures.s3.eu-west-3.amazonaws.com/fixtures/images';

    /**
     * Always available on the bucket: images missing from another theme are taken from it.
     */
    private const string FALLBACK_THEME = 'nature';

    private const int TOTAL_VARIANTS = 42;

    /**
     * Ratios (width / height) of imageUrlRandomRatio(), picked by lock.
     */
    private const array RATIOS = [
        16 / 9,
        1,
        4 / 3,
        3 / 4,
        9 / 16,
    ];

    /**
     * @var array<string, true> cache paths of the theme images that could not be fetched
     */
    private array $unavailableImages = [];

    /**
     * @var array<string, array{theme: string, orientation: string, variant: int, width: int, height: int, lock: int}>
     */
    private array $origins = [];

    public function imageUrlRandomRatio(
        string $workspaceId,
        string $lock,
        int $size = 1000,
        ?string $theme = null,
    ): string {
        if ($size <= 0) {
            throw new \InvalidArgumentException(sprintf('Size must be greater than 0, got %d', $size));
        }

        [$width, $height] = self::randomRatioSize($this->extractLockNumber($lock), $size);

        return $this->image($width, $height, $lock, $workspaceId, $theme);
    }

    /**
     * The size of the image of imageUrlRandomRatio() for a lock.
     *
     * @return array{int, int} width and height
     */
    public static function randomRatioSize(int $lockNumber, int $size): array
    {
        $ratio = self::RATIOS[$lockNumber % count(self::RATIOS)];

        if ($ratio >= 1) {
            return [$size, (int) round($size / $ratio)];
        }

        return [(int) round($size * $ratio), $size];
    }

    /**
     * The image of a theme that image() crops (at the centre) to the given size.
     *
     * @return array{orientation: string, variant: int}
     */
    public static function themeImage(int $width, int $height, int $lockNumber): array
    {
        return [
            'orientation' => $width >= $height ? 'landscape' : 'portrait',
            'variant' => ($lockNumber % self::TOTAL_VARIANTS) + 1,
        ];
    }

    /**
     * Where an image returned by this faker comes from, so that other fakers can describe it.
     * The theme is the one actually used, FALLBACK_THEME when the requested one lacks the image.
     *
     * @return array{theme: string, orientation: string, variant: int, width: int, height: int, lock: int}|null
     */
    public function getImageOrigin(string $path): ?array
    {
        return $this->origins[$path] ?? null;
    }

    public function image(
        float|int $width,
        float|int $height,
        string $lockNumber,
        string $pathPrefix,
        ?string $theme = null,
    ): string {
        $width = (int) round($width);
        $height = (int) round($height);

        $lockNumber = $this->extractLockNumber($lockNumber);
        ['orientation' => $orientation, 'variant' => $variant] = self::themeImage($width, $height, $lockNumber);
        $extension = 'jpg';
        $origin = [
            'theme' => $theme ?? self::FALLBACK_THEME,
            'orientation' => $orientation,
            'variant' => $variant,
            'width' => $width,
            'height' => $height,
            'lock' => $lockNumber,
        ];

        if (filter_var(getenv('FIXTURES_GENERATE_IMAGES'), FILTER_VALIDATE_BOOLEAN)) {
            return $this->recordOrigin($this->generateSolidColorImage(
                $width,
                $height,
                $lockNumber,
                $pathPrefix,
                $extension,
            ), $origin);
        }

        [$cachePath, $imageSrc, $origin['theme']] = $this->storeThemeImage(
            $pathPrefix,
            $origin['theme'],
            $orientation,
            $variant,
            $extension,
        );

        $croppedCacheKKey = $cachePath.sprintf('-%d-%d', $width, $height);
        if (null !== $cached = $this->getCachedFile($croppedCacheKKey, $extension)) {
            return $this->recordOrigin($this->storeOnBucket($pathPrefix, $extension, $cached), $origin);
        }

        $stream = $this->fileStorageManager->getStream($imageSrc);
        $tmpImage = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($tmpImage, $stream);
        fclose($stream);

        $imagick = new \Imagick($tmpImage);

        $imagick->cropThumbnailImage($width, $height);
        $imagick->setImagePage(0, 0, 0, 0);

        try {
            $imagick->writeImage($tmpImage);
            $imagick->clear();
            $imagick->destroy();

            $this->cacheFileFromPath(
                $croppedCacheKKey,
                $extension,
                $tmpImage,
            );

            return $this->recordOrigin($this->storeOnBucket($pathPrefix, $extension, $tmpImage), $origin);
        } finally {
            unlink($tmpImage);
        }
    }

    /**
     * @param array{theme: string, orientation: string, variant: int, width: int, height: int, lock: int} $origin
     */
    private function recordOrigin(string $path, array $origin): string
    {
        $this->origins[$path] = $origin;

        return $path;
    }

    /**
     * Themes are filled by hand on the bucket: a variant missing from the requested theme is
     * replaced by the same variant of the fallback theme, so that fixtures always load.
     *
     * @return array{string, string, string} the cache path of the image actually used, its stored path and its theme
     */
    private function storeThemeImage(
        string $pathPrefix,
        string $theme,
        string $orientation,
        int $variant,
        string $extension,
    ): array {
        $cachePath = sprintf('%s/%s-%d', $theme, $orientation, $variant);
        $url = sprintf('%s/%s/%s/%d.%s', self::BUCKET_URL, $theme, $orientation, $variant, $extension);

        if (self::FALLBACK_THEME === $theme) {
            return [$cachePath, $this->downloadAndStore($pathPrefix, $cachePath, $extension, $url), $theme];
        }

        if (!isset($this->unavailableImages[$cachePath])) {
            try {
                return [$cachePath, $this->downloadAndStore($pathPrefix, $cachePath, $extension, $url), $theme];
            } catch (\InvalidArgumentException $e) {
                $this->unavailableImages[$cachePath] = true;
                $this->logger->warning(sprintf('Image theme "%s" unavailable, falling back to "%s": %s', $theme, self::FALLBACK_THEME, $e->getMessage()));
            }
        }

        return $this->storeThemeImage($pathPrefix, self::FALLBACK_THEME, $orientation, $variant, $extension);
    }

    /**
     * The color is derived from the lock: two locks of the same size give two different files,
     * which the file analysis of the workspace would otherwise reject as duplicates.
     */
    private function generateSolidColorImage(
        int $width,
        int $height,
        int $lockNumber,
        string $pathPrefix,
        string $extension,
    ): string {
        $cachePath = sprintf('generated/%d-%d-%d', $lockNumber, $width, $height);
        if (null !== $cached = $this->getCachedFile($cachePath, $extension)) {
            return $this->storeOnBucket($pathPrefix, $extension, $cached);
        }

        $hue = ($lockNumber * 37) % 360;
        $imagick = new \Imagick();
        $imagick->newImage($width, $height, new \ImagickPixel(sprintf('hsl(%d, 60%%, 50%%)', $hue)));
        $imagick->setImageFormat($extension);

        $tmpImage = tempnam(sys_get_temp_dir(), 'img');
        try {
            $imagick->writeImage($tmpImage);
            $imagick->clear();
            $imagick->destroy();

            $this->cacheFileFromPath(
                $cachePath,
                $extension,
                $tmpImage,
            );

            return $this->storeOnBucket($pathPrefix, $extension, $tmpImage);
        } finally {
            unlink($tmpImage);
        }
    }

    private function storeOnBucket(string $pathPrefix, string $extension, string $src): string
    {
        $newPath = $this->pathGenerator->generatePath($extension, $pathPrefix.'/');
        $fd = fopen($src, 'r');
        try {
            $this->fileStorageManager->storeStream($newPath, $fd);
        } finally {
            fclose($fd);
        }

        return $newPath;
    }

    private function extractLockNumber(string $lock): int
    {
        if (!preg_match('#(\d+)$#', $lock, $matches)) {
            throw new \InvalidArgumentException(sprintf('Lock must end with a number, got "%s"', $lock));
        }

        return (int) $matches[1];
    }
}
