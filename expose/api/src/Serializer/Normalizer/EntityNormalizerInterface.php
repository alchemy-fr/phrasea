<?php

declare(strict_types=1);

namespace App\Serializer\Normalizer;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * @template T of object
 */
#[AutoconfigureTag(self::TAG)]
interface EntityNormalizerInterface
{
    final public const string TAG = 'app.entity_normalizer';

    /**
     * @param T                    $object
     * @param array<string, mixed> $context
     */
    public function normalize(object $object, array &$context = []): void;

    /**
     * @phpstan-assert-if-true T $object
     */
    public function support(mixed $object): bool;
}
