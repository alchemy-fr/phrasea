<?php

declare(strict_types=1);

namespace App\Tests\Unit\Fixture;

use Alchemy\CoreBundle\Fixture\Faker\ImageUrlFaker;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\File;
use App\Fixture\Faker\AssetAnnotationsFaker;
use App\Fixture\ImageSubject\AssetImageSubjects;
use App\Fixture\ImageSubject\ImageSubjectCatalog;
use App\Fixture\ImageSubject\Manifest\FashionImages;
use App\Fixture\ImageSubject\Manifest\MuseumImages;
use App\Fixture\ImageSubject\Manifest\ReportageImages;
use App\Fixture\ImageSubject\Manifest\StudioImages;
use Faker\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class ImageSubjectCatalogTest extends TestCase
{
    /**
     * A 3:2 original whose subjects are at the centre, on the left edge and on the top edge.
     */
    public const array SAMPLE_IMAGES = [
        'landscape/1' => [
            'size' => [1500, 1000],
            'scene' => [
                'Sample headline in %s',
                'Sample caption in %s.',
                'Légende d\'exemple à %s.',
            ],
            'subjects' => [
                ['label' => 'centre', 'box' => [0.4, 0.4, 0.2, 0.2]],
                ['label' => 'left edge', 'box' => [0.0, 0.1, 0.2, 0.2]],
                ['label' => 'top edge', 'box' => [0.1, 0.0, 0.3, 0.1]],
            ],
        ],
    ];

    /**
     * The annotated images of databox/api/fixtures: theme, first and last lock, annotation type of
     * each annotated keyword (the n-th keyword outlines the n-th visible subject).
     *
     * @var array<string, array{string, int, int, list<string>}>
     */
    private const array ANNOTATED_IMAGES = [
        'Northbeam Press' => ['reportage', 1, 66, ['rect', 'circle', 'target']],
        'Hollowtone Recording' => ['studio', 5, 24, ['rect', 'circle']],
        'Fernhollow Museum' => ['museum', 1, 64, ['rect', 'target']],
        'Linden & Rowe' => ['fashion', 1, 64, ['rect', 'circle']],
    ];

    /**
     * @return array<string, array{string, int, int, list<string>}>
     */
    public static function getAnnotatedImages(): array
    {
        return self::ANNOTATED_IMAGES;
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('getAnnotatedImages')]
    public function testEveryAnnotatedLockShowsEnoughSubjects(string $theme, int $firstLock, int $lastLock, array $types): void
    {
        $catalog = new ImageSubjectCatalog();

        for ($lock = $firstLock; $lock <= $lastLock; ++$lock) {
            [$width, $height] = ImageUrlFaker::randomRatioSize($lock, 1000);
            ['orientation' => $orientation, 'variant' => $variant] = ImageUrlFaker::themeImage($width, $height, $lock);
            $image = sprintf('%s/%s/%d (lock %d)', $theme, $orientation, $variant, $lock);

            $this->assertNotNull($catalog->getEntry($theme, $orientation, $variant), sprintf('%s is missing from the manifest', $image));
            $subjects = $catalog->getVisibleSubjects($theme, $orientation, $variant, $width, $height);
            $this->assertGreaterThanOrEqual(count($types), count($subjects), sprintf('%s: not enough visible subjects', $image));

            if ('reportage' === $theme) {
                $scene = $catalog->getScene($theme, $orientation, $variant);
                $this->assertNotNull($scene, sprintf('%s has no scene', $image));
                foreach ($scene as $text) {
                    $this->assertSame(1, substr_count($text, '%'), sprintf('%s: "%s" must contain "%%s" once and no other "%%"', $image, $text));
                    $this->assertStringContainsString('%s', $text);
                }
            }
        }
    }

    /**
     * @return array<string, array{string, array<string, array<string, mixed>>}>
     */
    public static function getManifests(): array
    {
        return [
            'fashion' => ['fashion', FashionImages::IMAGES],
            'museum' => ['museum', MuseumImages::IMAGES],
            'reportage' => ['reportage', ReportageImages::IMAGES],
            'studio' => ['studio', StudioImages::IMAGES],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $manifest
     */
    #[DataProvider('getManifests')]
    public function testManifestEntriesAreWellFormed(string $theme, array $manifest): void
    {
        foreach ($manifest as $key => $entry) {
            $this->assertMatchesRegularExpression('#^(landscape|portrait)/([1-9]|[1-3]\d|4[0-2])$#', $key);
            [$width, $height] = $entry['size'];
            $this->assertSame(str_starts_with($key, 'landscape'), $width >= $height, sprintf('%s/%s: orientation', $theme, $key));

            $labels = array_column($entry['subjects'], 'label');
            $this->assertSame(array_unique($labels), $labels, sprintf('%s/%s: a label designates one subject', $theme, $key));
            foreach ($entry['subjects'] as ['label' => $label, 'box' => [$x, $y, $w, $h]]) {
                $this->assertSame(strtolower(trim($label)), $label);
                $this->assertGreaterThanOrEqual(0, $x);
                $this->assertGreaterThanOrEqual(0, $y);
                $this->assertGreaterThan(0, $w);
                $this->assertGreaterThan(0, $h);
                $this->assertLessThanOrEqual(1.0001, $x + $w, sprintf('%s/%s: %s', $theme, $key, $label));
                $this->assertLessThanOrEqual(1.0001, $y + $h, sprintf('%s/%s: %s', $theme, $key, $label));
            }
        }
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('getAnnotatedImages')]
    public function testGeneratedAnnotationsAreValid(string $theme, int $firstLock, int $lastLock, array $types): void
    {
        /** @var array<string, array{theme: string, orientation: string, variant: int, width: int, height: int, lock: int}> $origins */
        $origins = [];
        $imageUrlFaker = $this->createStub(ImageUrlFaker::class);
        $imageUrlFaker->method('getImageOrigin')->willReturnCallback(static function (string $path) use (&$origins): ?array {
            return $origins[$path] ?? null;
        });
        $faker = new AssetAnnotationsFaker(Factory::create(), new AssetImageSubjects($imageUrlFaker, new ImageSubjectCatalog()));
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        for ($lock = $firstLock; $lock <= $lastLock; ++$lock) {
            [$width, $height] = ImageUrlFaker::randomRatioSize($lock, 1000);
            $path = sprintf('%s/%d.jpg', $theme, $lock);
            $origins[$path] = ['theme' => $theme, 'width' => $width, 'height' => $height, 'lock' => $lock]
                + ImageUrlFaker::themeImage($width, $height, $lock);
            $asset = $this->createAsset($path);

            $keywords = [];
            foreach ($types as $index => $type) {
                $keywords[] = $faker->imageKeyword($asset, $index);
                $annotations = $faker->imageAnnotations($asset, $index, $type);

                $this->assertCount(0, $validator->validatePropertyValue(Attribute::class, 'assetAnnotations', $annotations));
                $this->assertCount(1, $annotations);
                $this->assertShapeInFrame($annotations[0], $type, $width / $height, sprintf('%s lock %d #%d', $theme, $lock, $index));
            }
            $this->assertSame(array_unique($keywords), $keywords);
        }
    }

    /**
     * @return array<string, array{int, int, list<array{string, list<float>}>}>
     */
    public static function getCrops(): array
    {
        return [
            '1:1' => [1000, 1000, [
                ['centre', [0.35, 0.4, 0.3, 0.2]],
                ['top edge', [0.0, 0.0, 0.35, 0.1]],
            ]],
            '16:9' => [1000, 563, [
                ['centre', [0.4, 0.3816, 0.2, 0.2368]],
                ['left edge', [0.0, 0.0263, 0.2, 0.2368]],
            ]],
            '9:16' => [563, 1000, [
                ['centre', [0.2336, 0.4, 0.5329, 0.2]],
            ]],
        ];
    }

    /**
     * @param list<array{string, list<float>}> $expected
     */
    #[DataProvider('getCrops')]
    public function testCropKeepsTheVisibleSubjects(int $width, int $height, array $expected): void
    {
        $catalog = new ImageSubjectCatalog(['sample' => self::SAMPLE_IMAGES]);

        $subjects = $catalog->getVisibleSubjects('sample', 'landscape', 1, $width, $height);

        $this->assertSame(array_column($expected, 0), array_column($subjects, 'label'));
        foreach ($expected as $i => [, $box]) {
            foreach ($box as $j => $value) {
                $this->assertEqualsWithDelta($value, $subjects[$i]['box'][$j], 0.0001);
            }
        }
    }

    public function testUnknownImageHasNoSubject(): void
    {
        $catalog = new ImageSubjectCatalog(['sample' => self::SAMPLE_IMAGES]);

        $this->assertSame([], $catalog->getVisibleSubjects('sample', 'portrait', 1, 1000, 1000));
        $this->assertSame([], $catalog->getVisibleSubjects('nature', 'landscape', 1, 1000, 1000));
        $this->assertNull($catalog->getScene('nature', 'landscape', 1));
    }

    /**
     * @param array<string, mixed> $annotation
     * @param float                $ratio      width / height of the image
     */
    private function assertShapeInFrame(array $annotation, string $type, float $ratio, string $message): void
    {
        $this->assertSame($type, $annotation['type'], $message);
        $this->assertArrayNotHasKey('page', $annotation, $message);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $annotation['c'], $message);

        foreach (['x', 'y', 'w', 'h', 'r'] as $key) {
            if (isset($annotation[$key])) {
                $this->assertGreaterThanOrEqual(0, $annotation[$key], $message);
                $this->assertLessThanOrEqual(1, $annotation[$key], $message);
            }
        }

        $epsilon = 0.0001;
        if ('rect' === $type) {
            $this->assertLessThanOrEqual(1 + $epsilon, $annotation['x'] + $annotation['w'], $message);
            $this->assertLessThanOrEqual(1 + $epsilon, $annotation['y'] + $annotation['h'], $message);
        } elseif ('circle' === $type) {
            // The radius is relative to the width of the image
            $this->assertGreaterThan(0, $annotation['r'], $message);
            $this->assertLessThanOrEqual($annotation['x'] + $epsilon, $annotation['r'], $message);
            $this->assertLessThanOrEqual(1 - $annotation['x'] + $epsilon, $annotation['r'], $message);
            $this->assertLessThanOrEqual($annotation['y'] / $ratio + $epsilon, $annotation['r'], $message);
            $this->assertLessThanOrEqual((1 - $annotation['y']) / $ratio + $epsilon, $annotation['r'], $message);
        }
    }

    private function createAsset(string $path): Asset
    {
        $file = new File();
        $file->setPath($path);
        $asset = new Asset();
        $asset->setSource($file);

        return $asset;
    }
}
