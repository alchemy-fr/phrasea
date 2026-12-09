<?php

declare(strict_types=1);

namespace App\Serializer\Normalizer;

use App\Admin\ClientUrlGenerator;
use App\Entity\PublicationShare;

/**
 * @implements EntityNormalizerInterface<PublicationShare>
 */
final readonly class PublicationShareNormalizer implements EntityNormalizerInterface
{
    public function __construct(private ClientUrlGenerator $clientUrlGenerator)
    {
    }

    public function normalize(object $object, array &$context = []): void
    {
        $object->setUrl($this->clientUrlGenerator->generateShareUrl($object));
    }

    public function support(mixed $object): bool
    {
        return $object instanceof PublicationShare;
    }
}
