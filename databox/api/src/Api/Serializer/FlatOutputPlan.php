<?php

declare(strict_types=1);

namespace App\Api\Serializer;

/**
 * What FlatOutputNormalizer knows about the normalization of an output class in a
 * response, for a format and a set of serialization groups.
 *
 * @internal
 */
final class FlatOutputPlan
{
    /**
     * The "@type" given by the API Platform normalizer.
     */
    public ?string $type = null;

    /**
     * The normalized relations, by property then by related object.
     *
     * @var array<string, \WeakMap<object, mixed>>
     */
    public array $relations = [];

    /**
     * @param list<string>|null $properties the serialized properties, in order; null when the class cannot be replayed
     */
    public function __construct(
        public ?array $properties,
    ) {
    }
}
