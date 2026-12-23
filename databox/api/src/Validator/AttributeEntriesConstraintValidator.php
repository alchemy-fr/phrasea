<?php

declare(strict_types=1);

namespace App\Validator;

use App\Attribute\AttributeEntriesValidator;
use App\Entity\Core\Attribute;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class AttributeEntriesConstraintValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeEntriesValidator $entriesValidator,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AttributeEntriesConstraint) {
            throw new UnexpectedTypeException($constraint, AttributeEntriesConstraint::class);
        }

        // Only a new value adds to the count: the existing ones stay editable
        if (!$value instanceof Attribute || $this->em->contains($value)) {
            return;
        }

        foreach ($this->entriesValidator->getAddedValueErrors($value) as $error) {
            $this->context->buildViolation($error)
                ->atPath('value')
                ->addViolation();
        }
    }
}
