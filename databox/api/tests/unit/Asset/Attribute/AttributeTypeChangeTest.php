<?php

declare(strict_types=1);

namespace App\Tests\Unit\Asset\Attribute;

use App\Attribute\Type\AssetStatusAttributeType;
use App\Attribute\Type\AttributeTypeChangeService;
use App\Attribute\Type\AttributeTypeInterface;
use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\CodeAttributeType;
use App\Attribute\Type\CollectionPathAttributeType;
use App\Attribute\Type\ColorAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\DateTimeAttributeType;
use App\Attribute\Type\DurationAttributeType;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\FileSizeAttributeType;
use App\Attribute\Type\GeoPointAttributeType;
use App\Attribute\Type\HtmlAttributeType;
use App\Attribute\Type\IdAttributeType;
use App\Attribute\Type\IpAttributeType;
use App\Attribute\Type\JsonAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\PrivacyAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Attribute\Type\WebVttAttributeType;
use PHPUnit\Framework\TestCase;

class AttributeTypeChangeTest extends TestCase
{
    public function testAttributeTypeChange(): void
    {
        $changer = new AttributeTypeChangeService();

        $allTypes = self::getAllTypeNames();
        $this->assertContains(TextAttributeType::NAME, $allTypes);

        $strictFormats = [
            BooleanAttributeType::NAME,
            CollectionPathAttributeType::NAME,
            ColorAttributeType::NAME,
            DateAttributeType::NAME,
            DateTimeAttributeType::NAME,
            DurationAttributeType::NAME,
            FileSizeAttributeType::NAME,
            GeoPointAttributeType::NAME,
            IdAttributeType::NAME,
            IpAttributeType::NAME,
            NumberAttributeType::NAME,
            PrivacyAttributeType::NAME,
            AssetStatusAttributeType::NAME,
        ];

        $disallowedTranslations = [
            TextAttributeType::NAME => [
                ...$strictFormats,
            ],
            TextareaAttributeType::NAME => [
                ...$strictFormats,
                EntityAttributeType::NAME,
                KeywordAttributeType::NAME,
                TextAttributeType::NAME,
            ],
            CodeAttributeType::NAME => [
                ...$strictFormats,
                EntityAttributeType::NAME,
                KeywordAttributeType::NAME,
                TextAttributeType::NAME,
            ],
            HtmlAttributeType::NAME => [
                ...$strictFormats,
                EntityAttributeType::NAME,
                KeywordAttributeType::NAME,
                TextAttributeType::NAME,
            ],
            JsonAttributeType::NAME => [
                ...$strictFormats,
                EntityAttributeType::NAME,
                KeywordAttributeType::NAME,
                TextAttributeType::NAME,
            ],
            WebVttAttributeType::NAME => [
                ...$strictFormats,
                EntityAttributeType::NAME,
                KeywordAttributeType::NAME,
                TextAttributeType::NAME,
            ],
            BooleanAttributeType::NAME => array_filter($strictFormats, fn (string $t): bool => NumberAttributeType::NAME !== $t),
            CollectionPathAttributeType::NAME => [
                ...$strictFormats,
            ],
            ColorAttributeType::NAME => [
                ...$strictFormats,
            ],
            DateAttributeType::NAME => array_diff($strictFormats, [
                DateTimeAttributeType::NAME,
            ]),
            DateTimeAttributeType::NAME => array_diff($strictFormats, [
                DateAttributeType::NAME,
            ]),
            EntityAttributeType::NAME => [
                ...$strictFormats,
            ],
            AssetStatusAttributeType::NAME => [
                ...$strictFormats,
            ],
            GeoPointAttributeType::NAME => [
                ...$strictFormats,
            ],
            IpAttributeType::NAME => [
                ...$strictFormats,
            ],
            NumberAttributeType::NAME => [
                ...$strictFormats,
            ],
            KeywordAttributeType::NAME => [
                ...$strictFormats,
            ],
            DurationAttributeType::NAME => [
                ...$strictFormats,
            ],
            FileSizeAttributeType::NAME => [
                ...$strictFormats,
            ],
            IdAttributeType::NAME => [
                ...$strictFormats,
            ],
            PrivacyAttributeType::NAME => [
                ...$strictFormats,
            ],
        ];

        foreach ($allTypes as $t1Name) {
            foreach ($allTypes as $t2Name) {
                if ($t1Name === $t2Name) {
                    continue;
                }

                $canChangeType = $changer->canChangeType($t1Name, $t2Name);
                $message = sprintf('%s to %s', $t1Name, $t2Name);

                if (isset($disallowedTranslations[$t1Name]) && in_array($t2Name, $disallowedTranslations[$t1Name])) {
                    $this->assertFalse($canChangeType, $message);
                } else {
                    $this->assertTrue($canChangeType, $message);
                }
            }
        }
    }

    public function testGetAllowedTargetTypes(): void
    {
        $changer = new AttributeTypeChangeService();

        $fromDate = $changer->getAllowedTargetTypes(DateAttributeType::NAME);
        $this->assertContains(DateTimeAttributeType::NAME, $fromDate);
        $this->assertContains(TextAttributeType::NAME, $fromDate);
        $this->assertNotContains(NumberAttributeType::NAME, $fromDate);

        $this->assertNotContains(TextAttributeType::NAME, $changer->getAllowedTargetTypes(TextareaAttributeType::NAME));
        $this->assertSame([], $changer->getAllowedTargetTypes('unknown'));

        foreach (self::getAllTypeNames() as $from) {
            foreach ($changer->getAllowedTargetTypes($from) as $to) {
                $this->assertTrue($changer->canChangeType($from, $to), sprintf('%s to %s', $from, $to));
            }
        }
    }

    /**
     * Every attribute type of the application (the container registers each of them).
     *
     * @return string[]
     */
    private static function getAllTypeNames(): array
    {
        $names = [];
        foreach (glob(dirname(__DIR__, 4).'/src/Attribute/Type/*AttributeType.php') as $file) {
            $class = new \ReflectionClass('App\\Attribute\\Type\\'.basename($file, '.php'));
            if ($class->isInstantiable() && $class->implementsInterface(AttributeTypeInterface::class)) {
                /** @var class-string<AttributeTypeInterface> $typeClass */
                $typeClass = $class->getName();
                $names[] = $typeClass::getName();
            }
        }

        return $names;
    }
}
