<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute;

use App\Attribute\AttributeTypeRegistry;
use App\Attribute\AttributeValueChecker;
use App\Attribute\Type\CodeAttributeType;
use App\Attribute\Type\ColorAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\DurationAttributeType;
use App\Attribute\Type\FileSizeAttributeType;
use App\Attribute\Type\HtmlAttributeType;
use App\Attribute\Type\JsonAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Entity\Core\AttributeDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AttributeValueCheckerTest extends TestCase
{
    private AttributeValueChecker $checker;
    private AttributeTypeRegistry $registry;

    protected function setUp(): void
    {
        $types = [];
        foreach ([
            new TextAttributeType(),
            new TextareaAttributeType(),
            new KeywordAttributeType(),
            new CodeAttributeType(),
            new HtmlAttributeType(new \HTMLPurifier()),
            new JsonAttributeType(),
            new ColorAttributeType(),
            new NumberAttributeType(),
            new DurationAttributeType(),
            new FileSizeAttributeType(),
            new DateAttributeType(),
        ] as $type) {
            $types[$type::getName()] = $type;
        }

        $this->registry = new AttributeTypeRegistry($types);
        $this->checker = new AttributeValueChecker($this->registry);
    }

    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('getLengthCases')]
    public function testLengthLimits(string $type, ?int $min, ?int $max, mixed $value, ?array $expected): void
    {
        $definition = self::definition($type);
        $definition->setMinLength($min);
        $definition->setMaxLength($max);

        $this->assertSame($expected, $this->checker->getLimitErrors($definition, $this->normalize($definition, $value)));
    }

    /**
     * @return array<string, array{string, ?int, ?int, mixed, list<string>|null}>
     */
    public static function getLengthCases(): array
    {
        return [
            'no bound' => ['text', null, null, 'abc', null],
            'at the maximum' => ['text', null, 3, 'abc', null],
            'over the maximum' => ['text', null, 3, 'abcd', ['This value is too long: 4 characters, 3 at most']],
            'at the minimum' => ['text', 3, null, 'abc', null],
            'under the minimum' => ['text', 3, null, 'ab', ['This value is too short: 2 characters, 3 at least']],
            'one character' => ['text', 2, null, 'a', ['This value is too short: 1 character, 2 at least']],
            'within both bounds' => ['text', 2, 4, 'abc', null],
            'spaces are trimmed' => ['text', null, 3, '  abc  ', null],
            'accents count once' => ['text', null, 4, 'été!', null],
            'accents over the maximum' => ['text', null, 3, 'été!', ['This value is too long: 4 characters, 3 at most']],
            'emojis count once' => ['text', null, 2, '🎉🎉', null],
            'emojis over the maximum' => ['text', null, 2, '🎉🎉🎉', ['This value is too long: 3 characters, 2 at most']],
            'textarea' => ['textarea', null, 3, "ab\ncd", ['This value is too long: 5 characters, 3 at most']],
            'keyword' => ['keyword', 5, null, 'abc', ['This value is too short: 3 characters, 5 at least']],
            'keyword within bounds' => ['keyword', 1, 3, 'abc', null],
            'code ignores the bound' => ['code', null, 3, 'abcdef', null],
            'html ignores the bound' => ['html', null, 3, '<p>abcdef</p>', null],
            'json ignores the bound' => ['json', null, 3, '{"a": "abcdef"}', null],
            'color ignores the bound' => ['color', null, 3, '#ff0000', null],
            'number ignores the bound' => ['number', null, 3, 123456, null],
            'date ignores the bound' => ['date', null, 3, '2024-01-02', null],
        ];
    }

    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('getValueCases')]
    public function testValueLimits(string $type, ?float $min, ?float $max, mixed $value, ?array $expected): void
    {
        $definition = self::definition($type);
        $definition->setMinValue($min);
        $definition->setMaxValue($max);

        $this->assertSame($expected, $this->checker->getLimitErrors($definition, $this->normalize($definition, $value)));
    }

    /**
     * @return array<string, array{string, ?float, ?float, mixed, list<string>|null}>
     */
    public static function getValueCases(): array
    {
        return [
            'no bound' => ['number', null, null, 42, null],
            'at the maximum' => ['number', null, 10, 10, null],
            'over the maximum' => ['number', null, 10, 11, ['This value is too high: 11, 10 at most']],
            'at the minimum' => ['number', 5, null, 5, null],
            'under the minimum' => ['number', 5, null, 4, ['This value is too low: 4, 5 at least']],
            'numeric string' => ['number', 5, null, '4', ['This value is too low: 4, 5 at least']],
            'decimal within bounds' => ['number', 0.5, 1.5, 1.25, null],
            'decimal over the maximum' => ['number', null, 1.5, 1.51, ['This value is too high: 1.51, 1.5 at most']],
            'decimal string under the minimum' => ['number', 0.5, null, '0.49', ['This value is too low: 0.49, 0.5 at least']],
            'zero at a zero minimum' => ['number', 0, null, 0, null],
            'zero under the minimum' => ['number', 1, null, 0, ['This value is too low: 0, 1 at least']],
            'zero as a maximum' => ['number', null, 0, 1, ['This value is too high: 1, 0 at most']],
            'negative within bounds' => ['number', -10, -1, -5, null],
            'negative under the minimum' => ['number', -10, null, -11, ['This value is too low: -11, -10 at least']],
            'negative under a zero minimum' => ['number', 0, null, -0.5, ['This value is too low: -0.5, 0 at least']],
            'duration' => ['duration', null, 60, 61, ['This value is too high: 61, 60 at most']],
            'duration within bounds' => ['duration', 1, 60, 60, null],
            'filesize' => ['filesize', 1024, null, 1023, ['This value is too low: 1023, 1024 at least']],
            'text ignores the bound' => ['text', null, 10, '11', null],
            'keyword ignores the bound' => ['keyword', 5, null, '4', null],
        ];
    }

    public function testTheLimitsAreOnlyCheckedOnAValueOfTheRightType(): void
    {
        $definition = self::definition('number');
        $definition->setMaxValue(10);

        $this->assertSame(['Invalid number'], $this->checker->getTypeErrors($definition, 'abc'));
        $this->assertNull($this->checker->getLimitErrors($definition, 'abc'));
        $this->assertSame(['Invalid number'], $this->checker->getErrors($definition, 'abc'));
        $this->assertNull($this->checker->getTypeErrors($definition, 11));
        $this->assertSame(['This value is too high: 11, 10 at most'], $this->checker->getErrors($definition, 11));
        $this->assertNull($this->checker->getErrors($definition, 10));
    }

    public function testAStoredValueIsNormalizedBeforeBeingChecked(): void
    {
        $definition = self::definition('number');
        $definition->setMaxValue(10);
        $this->assertSame(['This value is too high: 11, 10 at most'], $this->checker->getDbValueErrors($definition, '11'));
        $this->assertNull($this->checker->getDbValueErrors($definition, '10'));
        $this->assertSame(['Invalid number'], $this->checker->getDbValueErrors($definition, 'abc'));

        $definition = self::definition('text');
        $definition->setMinLength(2);
        $this->assertSame(['This value is too short: 1 character, 2 at least'], $this->checker->getDbValueErrors($definition, 'a'));
        $this->assertNull($this->checker->getDbValueErrors($definition, ' '), 'an empty value is no value');
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->checker->getErrors(self::definition('unknown'), 'abc');
    }

    private function normalize(AttributeDefinition $definition, mixed $value): mixed
    {
        return $this->registry->getStrictType((string) $definition->getType())->normalizeValue($value);
    }

    private static function definition(string $type): AttributeDefinition
    {
        $definition = new AttributeDefinition();
        $definition->setName('Field');
        $definition->setType($type);

        return $definition;
    }
}
