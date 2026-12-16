<?php

declare(strict_types=1);

namespace App\Api\Serializer;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;

/**
 * Returns as it is an array holding nothing left to normalize: scalars, nulls and
 * arrays of them.
 *
 * The object normalizers hand each non scalar value of an object back to the
 * serializer, the embedded objects that API Platform has just normalized included:
 * the whole normalized tree under an object is walked again, value by value, at each
 * level of embedding. On a page of 50 assets, that is ~40000 calls to the serializer
 * giving back what they were given.
 *
 * Only applies below the root of an API response ("api_sub_level"), where the API
 * Platform collection normalizers treat any array as a raw collection: at the root, an
 * array is a collection of resources, with its pagination and its filters.
 *
 * Runs before the API Platform collection normalizers (-985).
 */
#[AutoconfigureTag('serializer.normalizer', ['priority' => -980])]
final class NormalizedArrayNormalizer implements NormalizerInterface
{
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        return $data;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if (!\is_array($data) || !isset($context['api_sub_level'])) {
            return false;
        }

        // An empty array may have to become an object, at any depth
        if (isset($context[Serializer::EMPTY_ARRAY_AS_OBJECT])) {
            return false;
        }

        return self::isNormalized($data);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['native-array' => false];
    }

    /**
     * @param array<mixed> $data
     */
    private static function isNormalized(array $data): bool
    {
        foreach ($data as $value) {
            if (null !== $value && !\is_scalar($value) && (!\is_array($value) || !self::isNormalized($value))) {
                return false;
            }
        }

        return true;
    }
}
