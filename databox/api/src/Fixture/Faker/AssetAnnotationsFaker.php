<?php

declare(strict_types=1);

namespace App\Fixture\Faker;

use App\Entity\Core\Asset;
use App\Entity\Traits\AssetAnnotationsInterface;
use App\Fixture\ImageSubject\AssetImageSubjects;
use Faker\Generator;
use Faker\Provider\Base as BaseProvider;

/**
 * Annotations of the fixture assets. On images, a keyword and its annotation designate a subject
 * really visible in the image (see ImageSubjectCatalog): the $index-th one, from the most salient,
 * so that the annotated keywords of an asset outline different subjects.
 */
class AssetAnnotationsFaker extends BaseProvider
{
    public function __construct(
        Generator $generator,
        private readonly AssetImageSubjects $assetImageSubjects,
    ) {
        parent::__construct($generator);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function assetAnnotationsCue(): array
    {
        return [
            [
                'type' => AssetAnnotationsInterface::TYPE_CUE,
                't' => random_int(0, 10),
            ],
        ];
    }

    public function imageKeyword(Asset $asset, int $index): string
    {
        return $this->getSubject($asset, $index)['label'];
    }

    /**
     * @param string $type "rect" (the box of the subject), "circle" or "target" (at the centre of the box)
     *
     * @return list<array<string, mixed>>
     */
    public function imageAnnotations(Asset $asset, int $index, string $type): array
    {
        [$x, $y, $w, $h] = $this->getSubject($asset, $index)['box'];
        $centerX = $x + $w / 2;
        $centerY = $y + $h / 2;

        $annotation = match ($type) {
            AssetAnnotationsInterface::TYPE_RECTANGLE => [
                'type' => $type,
                'x' => round($x, 4),
                'y' => round($y, 4),
                'w' => round($w, 4),
                'h' => round($h, 4),
            ],
            AssetAnnotationsInterface::TYPE_CIRCLE => [
                'type' => $type,
                'x' => round($centerX, 4),
                'y' => round($centerY, 4),
                'r' => round($this->getCircleRadius($centerX, $centerY, $w, $h, $this->assetImageSubjects->getRatio($asset)), 4),
            ],
            AssetAnnotationsInterface::TYPE_TARGET => [
                'type' => $type,
                'x' => round($centerX, 4),
                'y' => round($centerY, 4),
            ],
            default => throw new \InvalidArgumentException(sprintf('Unsupported annotation type "%s"', $type)),
        };

        return [
            $annotation + [
                'c' => $this->randomColor(),
                's' => $this->randomSize(),
            ],
        ];
    }

    /**
     * The radius of a circle annotation is relative to the width of the image: the diameter of the
     * circle is the mean of the sides of the box (an elongated subject is not drowned in a circle
     * spanning its long side), and the circle stays in the image.
     *
     * @param float $ratio width / height of the image
     */
    private function getCircleRadius(float $centerX, float $centerY, float $w, float $h, float $ratio): float
    {
        return min(
            ($w + $h / $ratio) / 4,
            $centerX,
            1 - $centerX,
            $centerY / $ratio,
            (1 - $centerY) / $ratio,
        );
    }

    /**
     * @return array{label: string, box: array{float, float, float, float}}
     */
    private function getSubject(Asset $asset, int $index): array
    {
        $subjects = $this->assetImageSubjects->getSubjects($asset);

        return $subjects[$index] ?? throw new \LogicException(sprintf('The image of the asset "%s" shows %d subjects in the manifest of ImageSubjectCatalog, the subject #%d is required', $asset->getSource()?->getPath(), count($subjects), $index));
    }

    private function randomColor(): string
    {
        return sprintf('#%02x%02x%02x', random_int(0, 255), random_int(0, 255), random_int(0, 255));
    }

    /**
     * Stroke width, relative to the width of the image.
     */
    private function randomSize(): float
    {
        return random_int(2, 6) / 1000;
    }
}
