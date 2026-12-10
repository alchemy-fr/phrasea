<?php

declare(strict_types=1);

namespace App\Serializer\Normalizer;

use Alchemy\StorageBundle\Storage\UrlSigner;
use App\Entity\Asset;

readonly class AssetNormalizer implements EntityNormalizerInterface
{
    public function __construct(private UrlSigner $urlSigner)
    {
    }

    /**
     * @param Asset                $object
     * @param array<string, mixed> $context
     */
    public function normalize($object, array &$context = []): void
    {
        $object->setUrl($this->urlSigner->getSignedUrl($object->getPath(), [
            'type' => $object->getMimeType(),
            'inline' => true,
        ]));
    }

    public function support(object $object): bool
    {
        return $object instanceof Asset;
    }
}
