<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Core\Attribute;
use App\Repository\Core\AttributeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

class UniqueAttributeConstraintValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param Attribute               $value
     * @param SameWorkspaceConstraint $constraint
     */
    public function validate($value, Constraint $constraint): void
    {
        $definition = $value->getDefinition();
        $asset = $value->getAsset();
        if (null === $definition || null === $asset) {
            return;
        }

        // A suggestion sits next to the value it would replace
        if ($definition->isMultiple() || Attribute::STATUS_VALID !== $value->getStatus()) {
            return;
        }

        /** @var AttributeRepository $repository */
        $repository = $this->em->getRepository(Attribute::class);
        $duplicates = $repository->getDuplicates($value);

        if (!empty($duplicates)) {
            $this->context
                ->buildViolation(sprintf(
                    'Attribute "%s" already exists for asset "%s" in workspace "%s"',
                    $definition->getName(),
                    $asset->getId(),
                    $definition->getWorkspaceId()
                ))
                ->addViolation();
        }
    }
}
