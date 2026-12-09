<?php

declare(strict_types=1);

namespace App\Serializer;

use App\Serializer\Normalizer\EntityNormalizerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class EntityNormalizer
{
    public function __construct(
        /**
         * @var iterable<EntityNormalizerInterface<object>>
         */
        #[AutowireIterator(EntityNormalizerInterface::TAG)]
        private iterable $normalizers,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function normalize(mixed $object, array &$context = []): void
    {
        foreach ($this->normalizers as $normalizer) {
            if ($normalizer->support($object)) {
                $normalizer->normalize($object, $context);
            }
        }
    }
}
