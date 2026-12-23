<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute\Type;

use App\Attribute\Type\AbstractAttributeType;
use App\Attribute\Type\AttributeTypeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The types inherit from each other (Entity from Text, Html from Code from Textarea, Color from Keyword…):
 * the limits each one supports are stated here one by one.
 */
class AttributeTypeLimitsTest extends TestCase
{
    private const array LENGTH = ['text', 'textarea', 'keyword'];
    private const array VALUE = ['number', 'duration', 'filesize'];

    /**
     * @param class-string<AttributeTypeInterface> $class
     */
    #[DataProvider('getTypes')]
    public function testSupportedLimits(string $class): void
    {
        $type = new \ReflectionClass($class)->newInstanceWithoutConstructor();

        $this->assertSame(in_array($class::getName(), self::LENGTH, true), $type->supportsLengthLimits(), 'length limits');
        $this->assertSame(in_array($class::getName(), self::VALUE, true), $type->supportsValueLimits(), 'value limits');
    }

    /**
     * @return array<string, array{class-string<AttributeTypeInterface>}>
     */
    public static function getTypes(): array
    {
        $types = [];
        foreach (glob(__DIR__.'/../../../../src/Attribute/Type/*AttributeType.php') ?: [] as $file) {
            /** @var class-string<AttributeTypeInterface> $class */
            $class = 'App\\Attribute\\Type\\'.basename($file, '.php');
            if (AbstractAttributeType::class !== $class) {
                $types[$class::getName()] = [$class];
            }
        }

        return $types;
    }

    public function testEveryTypeIsCovered(): void
    {
        $names = array_keys(self::getTypes());

        $this->assertCount(21, $names);
        $this->assertSame([], array_diff([...self::LENGTH, ...self::VALUE], $names));
    }
}
