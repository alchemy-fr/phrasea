<?php

declare(strict_types=1);

namespace App\Fixture\ImageSubject;

use Alchemy\CoreBundle\Fixture\Faker\ImageUrlFaker;
use App\Entity\Core\Asset;

/**
 * Describes the image of a fixture asset, whose source file was produced by ImageUrlFaker.
 *
 * @phpstan-import-type Subject from ImageSubjectCatalog
 */
final readonly class AssetImageSubjects
{
    public function __construct(
        private ImageUrlFaker $imageUrlFaker,
        private ImageSubjectCatalog $catalog,
    ) {
    }

    /**
     * The visible subjects of the image of the asset, from the most salient, with their box relative to the asset.
     *
     * @return list<Subject>
     */
    public function getSubjects(Asset $asset): array
    {
        $origin = $this->getOrigin($asset);

        return $this->catalog->getVisibleSubjects($origin['theme'], $origin['orientation'], $origin['variant'], $origin['width'], $origin['height']);
    }

    /**
     * The width / height ratio of the image of the asset.
     */
    public function getRatio(Asset $asset): float
    {
        $origin = $this->getOrigin($asset);

        return $origin['width'] / $origin['height'];
    }

    /**
     * Headline, English caption and French caption of the image of the asset; "%s" is the city.
     *
     * @return array{string, string, string}
     */
    public function getScene(Asset $asset): array
    {
        $origin = $this->getOrigin($asset);

        return $this->catalog->getScene($origin['theme'], $origin['orientation'], $origin['variant'])
            ?? throw new \LogicException(sprintf('No scene for the image "%s/%s/%d": add it to the manifest of ImageSubjectCatalog', $origin['theme'], $origin['orientation'], $origin['variant']));
    }

    /**
     * @return array{theme: string, orientation: string, variant: int, width: int, height: int, lock: int}
     */
    private function getOrigin(Asset $asset): array
    {
        $path = $asset->getSource()?->getPath();

        return (null !== $path ? $this->imageUrlFaker->getImageOrigin($path) : null)
            ?? throw new \LogicException(sprintf('The source of the asset "%s" was not produced by ImageUrlFaker in this load', $path ?? $asset->getId()));
    }
}
