<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Consistency of the limits of an attribute definition: length (minLength, maxLength), numeric value
 * (minValue, maxValue) and number of values (minEntries, maxEntries).
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class AttributeDefinitionLimitsConstraint extends Constraint
{
    public string $minGreaterThanMaxMessage = 'The minimum must not exceed the maximum.';
    public string $negativeMessage = 'This value should be either positive or zero.';
    public string $maxTooLowMessage = 'This value should be 1 or more.';
    public string $lengthNotSupportedMessage = 'A "{{ type }}" attribute has no length limit.';
    public string $valueNotSupportedMessage = 'A "{{ type }}" attribute has no value limit.';
    public string $notMultipleMessage = 'Only a multiple values attribute can limit its number of values.';

    #[\Override]
    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
