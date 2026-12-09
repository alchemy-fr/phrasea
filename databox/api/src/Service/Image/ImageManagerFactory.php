<?php

declare(strict_types=1);

namespace App\Service\Image;

use Intervention\Image\ImageManager;

final class ImageManagerFactory
{
    /**
     * @param array<string, mixed> $options
     */
    public function createManager(array $options = []): ImageManager
    {
        return new ImageManager(array_merge(
            ['driver' => 'imagick'],
            $options
        ));
    }
}
