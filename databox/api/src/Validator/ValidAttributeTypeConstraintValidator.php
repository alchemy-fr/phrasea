<?php

declare(strict_types=1);

namespace App\Validator;

use App\Attribute\AttributeTypeRegistry;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class ValidAttributeTypeConstraintValidator extends ConstraintValidator
{
    public function __construct(
        private readonly AttributeTypeRegistry $attributeTypeRegistry,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidAttributeTypeConstraint) {
            throw new UnexpectedTypeException($constraint, ValidAttributeTypeConstraint::class);
        }

        if (null === $value) {
            return;
        }

        if (!is_string($value) || null === $this->attributeTypeRegistry->getType($value)) {
            $this->context
                ->buildViolation($constraint->message)
                ->setParameter('{{ type }}', is_scalar($value) ? (string) $value : get_debug_type($value))
                ->addViolation();
        }
    }
}
