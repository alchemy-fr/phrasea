<?php

declare(strict_types=1);

namespace App\Attribute;

use App\Attribute\Type\AttributeTypeInterface;
use App\Entity\Core\AttributeDefinition;

/**
 * The only place where a normalized value ({@see AttributeTypeInterface::normalizeValue()}) is judged against
 * the type of its definition and against the limits set on the definition (length, numeric value).
 *
 * A limit set on a definition whose type does not support it is ignored.
 */
final readonly class AttributeValueChecker
{
    public function __construct(
        private AttributeTypeRegistry $typeRegistry,
    ) {
    }

    /**
     * @return list<string>|null
     */
    public function getTypeErrors(AttributeDefinition $definition, mixed $normalizedValue): ?array
    {
        return $this->getType($definition)->validate($normalizedValue) ?: null;
    }

    /**
     * @return list<string>|null
     */
    public function getLimitErrors(AttributeDefinition $definition, mixed $normalizedValue): ?array
    {
        if (!$definition->hasValueLimits()) {
            return null;
        }

        $type = $this->getType($definition);
        $errors = [];
        if ($type->supportsLengthLimits()) {
            $errors = $this->getLengthErrors($definition, $normalizedValue);
        }
        if ($type->supportsValueLimits()) {
            $errors = [...$errors, ...$this->getNumericErrors($definition, $normalizedValue)];
        }

        return $errors ?: null;
    }

    /**
     * The errors of type, or the errors of limits of a value of the right type.
     *
     * @return list<string>|null
     */
    public function getErrors(AttributeDefinition $definition, mixed $normalizedValue): ?array
    {
        return $this->getTypeErrors($definition, $normalizedValue)
            ?? $this->getLimitErrors($definition, $normalizedValue);
    }

    /**
     * The errors of a value as stored in database.
     *
     * @return list<string>|null
     */
    public function getDbValueErrors(AttributeDefinition $definition, string $dbValue): ?array
    {
        $normalized = $this->getType($definition)->normalizeValue($dbValue);
        if (null === $normalized) {
            return null;
        }

        return $this->getErrors($definition, $normalized);
    }

    /**
     * @return list<string>
     */
    private function getLengthErrors(AttributeDefinition $definition, mixed $value): array
    {
        if (!\is_scalar($value) && !$value instanceof \Stringable) {
            return [];
        }

        $length = mb_strlen(trim((string) $value));
        $min = $definition->getMinLength();
        if (null !== $min && $length < $min) {
            return [sprintf('This value is too short: %s, %d at least', self::formatLength($length), $min)];
        }
        $max = $definition->getMaxLength();
        if (null !== $max && $length > $max) {
            return [sprintf('This value is too long: %s, %d at most', self::formatLength($length), $max)];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function getNumericErrors(AttributeDefinition $definition, mixed $value): array
    {
        if (!is_numeric($value)) {
            return [];
        }

        $number = $value + 0;
        $min = $definition->getMinValue();
        if (null !== $min && $number < $min) {
            return [sprintf('This value is too low: %s, %s at least', self::formatNumber($number), self::formatNumber($min))];
        }
        $max = $definition->getMaxValue();
        if (null !== $max && $number > $max) {
            return [sprintf('This value is too high: %s, %s at most', self::formatNumber($number), self::formatNumber($max))];
        }

        return [];
    }

    private function getType(AttributeDefinition $definition): AttributeTypeInterface
    {
        $name = (string) $definition->getType();

        return $this->typeRegistry->getType($name)
            ?? throw new \InvalidArgumentException(sprintf('Attribute type "%s" not found', $name));
    }

    private static function formatLength(int $length): string
    {
        return sprintf('%d %s', $length, 1 === $length ? 'character' : 'characters');
    }

    private static function formatNumber(int|float $number): string
    {
        return (string) (\is_float($number) && floor($number) === $number && abs($number) < 1e15 ? (int) $number : $number);
    }
}
