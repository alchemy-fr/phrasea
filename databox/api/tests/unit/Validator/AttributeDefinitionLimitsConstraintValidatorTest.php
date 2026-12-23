<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Entity\Core\AttributeDefinition;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use App\Validator\AttributeDefinitionLimitsConstraint;
use App\Validator\AttributeDefinitionLimitsConstraintValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<AttributeDefinitionLimitsConstraintValidator>
 */
class AttributeDefinitionLimitsConstraintValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): AttributeDefinitionLimitsConstraintValidator
    {
        return new AttributeDefinitionLimitsConstraintValidator(AttributeTypeRegistryTestFactory::create());
    }

    public function testConsistentLimitsAreAccepted(): void
    {
        $text = self::definition('text', multiple: true);
        $text->setMinLength(0);
        $text->setMaxLength(1);
        $text->setMinEntries(2);
        $text->setMaxEntries(2);
        $this->validator->validate($text, new AttributeDefinitionLimitsConstraint());

        $number = self::definition('number');
        $number->setMinValue(-1.5);
        $number->setMaxValue(-1.5);
        $this->validator->validate($number, new AttributeDefinitionLimitsConstraint());

        $this->validator->validate(self::definition('date'), new AttributeDefinitionLimitsConstraint());

        $this->assertNoViolation();
    }

    public function testMinimumOverTheMaximum(): void
    {
        $definition = self::definition('text', multiple: true);
        $definition->setMinLength(5);
        $definition->setMaxLength(4);
        $definition->setMinEntries(3);
        $definition->setMaxEntries(2);
        $this->validator->validate($definition, new AttributeDefinitionLimitsConstraint());

        $this
            ->buildViolation('The minimum must not exceed the maximum.')->atPath('property.path.minLength')
            ->buildNextViolation('The minimum must not exceed the maximum.')->atPath('property.path.minEntries')
            ->assertRaised();
    }

    public function testMinimumValueOverTheMaximum(): void
    {
        $definition = self::definition('number');
        $definition->setMinValue(1.5);
        $definition->setMaxValue(1);
        $this->validator->validate($definition, new AttributeDefinitionLimitsConstraint());

        $this->buildViolation('The minimum must not exceed the maximum.')->atPath('property.path.minValue')->assertRaised();
    }

    public function testNegativeAndZeroCounts(): void
    {
        $definition = self::definition('keyword', multiple: true);
        $definition->setMinLength(-1);
        $definition->setMaxEntries(0);
        $this->validator->validate($definition, new AttributeDefinitionLimitsConstraint());

        $this
            ->buildViolation('This value should be either positive or zero.')->atPath('property.path.minLength')
            ->buildNextViolation('This value should be 1 or more.')->atPath('property.path.maxEntries')
            ->assertRaised();
    }

    public function testLimitsTheTypeDoesNotSupport(): void
    {
        $definition = self::definition('date');
        $definition->setMaxLength(10);
        $definition->setMinValue(1);
        $this->validator->validate($definition, new AttributeDefinitionLimitsConstraint());

        $this
            ->buildViolation('A "{{ type }}" attribute has no length limit.')
            ->setParameter('{{ type }}', 'date')
            ->atPath('property.path.maxLength')
            ->buildNextViolation('A "{{ type }}" attribute has no value limit.')
            ->setParameter('{{ type }}', 'date')
            ->atPath('property.path.minValue')
            ->assertRaised();
    }

    public function testValueLimitsOnATextAndLengthLimitsOnANumber(): void
    {
        $text = self::definition('text');
        $text->setMaxValue(10);
        $this->validator->validate($text, new AttributeDefinitionLimitsConstraint());

        $number = self::definition('number');
        $number->setMinLength(1);
        $this->validator->validate($number, new AttributeDefinitionLimitsConstraint());

        $this
            ->buildViolation('A "{{ type }}" attribute has no value limit.')
            ->setParameter('{{ type }}', 'text')
            ->atPath('property.path.maxValue')
            ->buildNextViolation('A "{{ type }}" attribute has no length limit.')
            ->setParameter('{{ type }}', 'number')
            ->atPath('property.path.minLength')
            ->assertRaised();
    }

    public function testEntriesOnASingleValuedAttribute(): void
    {
        $definition = self::definition('text');
        $definition->setMinEntries(1);
        $this->validator->validate($definition, new AttributeDefinitionLimitsConstraint());

        $this
            ->buildViolation('Only a multiple values attribute can limit its number of values.')
            ->setParameter('{{ type }}', 'text')
            ->atPath('property.path.minEntries')
            ->assertRaised();
    }

    private static function definition(string $type, bool $multiple = false): AttributeDefinition
    {
        $definition = new AttributeDefinition();
        $definition->setType($type);
        $definition->setMultiple($multiple);

        return $definition;
    }
}
