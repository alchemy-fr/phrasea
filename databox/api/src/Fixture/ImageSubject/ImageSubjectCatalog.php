<?php

declare(strict_types=1);

namespace App\Fixture\ImageSubject;

use App\Fixture\ImageSubject\Manifest\FashionImages;
use App\Fixture\ImageSubject\Manifest\MuseumImages;
use App\Fixture\ImageSubject\Manifest\ReportageImages;
use App\Fixture\ImageSubject\Manifest\StudioImages;

/**
 * What the theme images of the fixtures bucket show, written by hand in Manifest/<Theme>Images after
 * looking at each image: the visible subjects (from the most salient) with their box and, for the
 * news photos, a headline and its captions. The manifest describes the original image: the subjects
 * of an asset are those still visible once the original is cropped at the centre to the size of the
 * asset (see ImageUrlFaker::image()).
 *
 * An image added to a theme of the bucket needs its entry in the manifest of the theme.
 *
 * A box is [x, y, width, height]: its top left corner and its size, relative to the image (0..1).
 *
 * @phpstan-type Box array{float, float, float, float}
 * @phpstan-type Subject array{label: string, box: Box}
 * @phpstan-type Entry array{size: array{int, int}, scene?: array{string, string, string}, subjects: list<Subject>}
 */
final class ImageSubjectCatalog
{
    /**
     * Share of the area of a subject that must remain in the crop for the subject to be visible.
     */
    private const float MIN_VISIBLE_SHARE = 0.6;

    /**
     * @var array<string, array<string, Entry>>
     */
    private readonly array $manifests;

    /**
     * @param array<string, array<string, Entry>>|null $manifests the images by theme, the manifests of the bucket by default
     */
    public function __construct(?array $manifests = null)
    {
        $this->manifests = $manifests ?? [
            'fashion' => FashionImages::IMAGES,
            'museum' => MuseumImages::IMAGES,
            'reportage' => ReportageImages::IMAGES,
            'studio' => StudioImages::IMAGES,
        ];
    }

    /**
     * @return Entry|null
     */
    public function getEntry(string $theme, string $orientation, int $variant): ?array
    {
        return $this->manifests[$theme][$orientation.'/'.$variant] ?? null;
    }

    /**
     * Headline, English caption and French caption of the image; "%s" is the city.
     *
     * @return array{string, string, string}|null
     */
    public function getScene(string $theme, string $orientation, int $variant): ?array
    {
        return $this->getEntry($theme, $orientation, $variant)['scene'] ?? null;
    }

    /**
     * The subjects of the image still visible once cropped at the centre to width x height, from
     * the most salient, with their box relative to the cropped image.
     *
     * @return list<Subject>
     */
    public function getVisibleSubjects(string $theme, string $orientation, int $variant, int $width, int $height): array
    {
        $entry = $this->getEntry($theme, $orientation, $variant);
        if (null === $entry) {
            return [];
        }

        [$cropX, $cropY, $cropW, $cropH] = self::getCropWindow($entry['size'][0], $entry['size'][1], $width, $height);

        $subjects = [];
        foreach ($entry['subjects'] as $subject) {
            [$x, $y, $w, $h] = $subject['box'];
            $left = max($x, $cropX);
            $top = max($y, $cropY);
            $right = min($x + $w, $cropX + $cropW);
            $bottom = min($y + $h, $cropY + $cropH);
            if ($right <= $left || $bottom <= $top
                || ($right - $left) * ($bottom - $top) < self::MIN_VISIBLE_SHARE * $w * $h) {
                continue;
            }

            $subjects[] = [
                'label' => $subject['label'],
                'box' => [
                    ($left - $cropX) / $cropW,
                    ($top - $cropY) / $cropH,
                    ($right - $left) / $cropW,
                    ($bottom - $top) / $cropH,
                ],
            ];
        }

        return $subjects;
    }

    /**
     * The part of an image of $imageWidth x $imageHeight kept by a centre crop to the ratio of
     * $width x $height, as Imagick::cropThumbnailImage() does.
     *
     * @return Box
     */
    public static function getCropWindow(int $imageWidth, int $imageHeight, int $width, int $height): array
    {
        $imageRatio = $imageWidth / $imageHeight;
        $ratio = $width / $height;

        if ($ratio > $imageRatio) {
            $share = $imageRatio / $ratio;

            return [0.0, (1 - $share) / 2, 1.0, $share];
        }

        $share = $ratio / $imageRatio;

        return [(1 - $share) / 2, 0.0, $share, 1.0];
    }
}
