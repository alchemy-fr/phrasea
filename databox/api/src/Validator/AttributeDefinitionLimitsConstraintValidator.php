<?php

declare(strict_types=1);

namespace App\Validator;

use App\Attribute\AttributeTypeRegistry;
use App\Entity\Core\AttributeDefinition;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class AttributeDefinitionLimitsConstraintValidator extends ConstraintValidator
{
    public function __construct(
        private readonly AttributeTypeRegistry $typeRegistry,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AttributeDefinitionLimitsConstraint) {
            throw new UnexpectedTypeException($constraint, AttributeDefinitionLimitsConstraint::class);
        }
        if (!$value instanceof AttributeDefinition) {
            return;
        }

        $typeName = (string) $value->getType();
        $type = $this->typeRegistry->getType($typeName);

        $this->validateCount($constraint, 'minLength', 'maxLength', $value->getMinLength(), $value->getMaxLength());
        if (null !== $type && !$type->supportsLengthLimits()) {
            $this->refuse($constraint->lengthNotSupportedMessage, $typeName, [
                'minLength' => $value->getMinLength(),
                'maxLength' => $value->getMaxLength(),
            ]);
        }

        $minValue = $value->getMinValue();
        $maxValue = $value->getMaxValue();
        if (null !== $minValue && null !== $maxValue && $minValue > $maxValue) {
            $this->context->buildViolation($constraint->minGreaterThanMaxMessage)
                ->atPath('minValue')
                ->addViolation();
        }
        if (null !== $type && !$type->supportsValueLimits()) {
            $this->refuse($constraint->valueNotSupportedMessage, $typeName, [
                'minValue' => $minValue,
                'maxValue' => $maxValue,
            ]);
        }

        $this->validateCount($constraint, 'minEntries', 'maxEntries', $value->getMinEntries(), $value->getMaxEntries());
        if (!$value->isMultiple()) {
            $this->refuse($constraint->notMultipleMessage, $typeName, [
                'minEntries' => $value->getMinEntries(),
                'maxEntries' => $value->getMaxEntries(),
            ]);
        }
    }

    private function validateCount(AttributeDefinitionLimitsConstraint $constraint, string $minPath, string $maxPath, ?int $min, ?int $max): void
    {
        if (null !== $min && $min < 0) {
            $this->context->buildViolation($constraint->negativeMessage)
                ->atPath($minPath)
                ->addViolation();
        }
        if (null !== $max && $max < 1) {
            $this->context->buildViolation($constraint->maxTooLowMessage)
                ->atPath($maxPath)
                ->addViolation();
        }
        if (null !== $min && null !== $max && $min > $max) {
            $this->context->buildViolation($constraint->minGreaterThanMaxMessage)
                ->atPath($minPath)
                ->addViolation();
        }
    }

    /**
     * @param array<string, int|float|null> $bounds the bounds that have no meaning on the definition, by field
     */
    private function refuse(string $message, string $typeName, array $bounds): void
    {
        foreach ($bounds as $path => $bound) {
            if (null !== $bound) {
                $this->context->buildViolation($message)
                    ->setParameter('{{ type }}', $typeName)
                    ->atPath($path)
                    ->addViolation();
            }
        }
    }
}
