<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

/**
 * The values proposed by the model for a target, normalized for their attribute type.
 */
final readonly class DescriptionProposal
{
    /**
     * @param list<string|int|float|bool> $values        stored values (one for a single-valued attribute), the IDs of the entities for an "entity" attribute
     * @param list<string|int|float|bool> $displayValues the values as shown to a user (the terms for an "entity" attribute)
     * @param bool                        $clear         without values, removes the values of the target (written directly only, never suggested)
     */
    public function __construct(
        public DescriptionTarget $target,
        public array $values,
        public array $displayValues,
        public bool $clear = false,
    ) {
    }
}
