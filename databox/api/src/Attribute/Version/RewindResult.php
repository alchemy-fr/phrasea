<?php

declare(strict_types=1);

namespace App\Attribute\Version;

final readonly class RewindResult
{
    /**
     * @param list<array<string, mixed>> $state  the items of the attribute rebuilt (see AttributeStateReader)
     * @param bool                       $clean  whether every version applied exactly to the state
     * @param bool                       $broken whether a text patch could not be applied: the state is unusable
     */
    public function __construct(
        public array $state,
        public bool $clean,
        public bool $broken,
    ) {
    }
}
