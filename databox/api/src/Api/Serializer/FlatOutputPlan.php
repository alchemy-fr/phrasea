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
     * Whether a replay has given what the API Platform normalizer answered for the same DTO:
     * the class is only replayed once it has.
     */
    public bool $verified = false;

    /**
     * The normalized relations, by property then by related object.
     *
     * @var array<string, \WeakMap<object, mixed>>
     */
    public array $relations = [];

    /**
     * @param array<string, string|null>|null $properties how to read each serialized property, in order: the name of
     *                                                    its getter, an empty string for a public property, null for
     *                                                    the property accessor; null when the class cannot be replayed
     * @param array<string, true>             $nullOnly   the properties replayed only when null
     */
    public function __construct(
        public ?array $properties,
        public array $nullOnly = [],
    ) {
    }
}
