<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * A value added on its own to a multiple attribute never exceeds the "maxEntries" of its definition.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class AttributeEntriesConstraint extends Constraint
{
    #[\Override]
    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
