<?php

declare(strict_types=1);

namespace App\Tests\Unit\Asset\Attribute;

use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Service\Asset\Attribute\Index\AttributeIndex;
use PHPUnit\Framework\TestCase;

class AttributeIndexTest extends TestCase
{
    public function testDefinitionsAreReadByPositionThenInTheOrderTheyWereAdded(): void
    {
        $last = self::createDefinition(2);
        $first = self::createDefinition(1);
        $second = self::createDefinition(1);

        $index = new AttributeIndex();
        $attributes = [];
        foreach ([$last, $first, $second] as $definition) {
            $index->addAttribute($attributes[] = self::createAttribute($definition));
        }

        $this->assertSame([$first->getId(), $second->getId(), $last->getId()], array_keys($index->getDefinitions()));
        $this->assertSame([$attributes[1], $attributes[2], $attributes[0]], $index->getFlattenAttributes());

        $before = self::createDefinition(0);
        $index->addAttribute($added = self::createAttribute($before));
        $index->removeDefinition($second->getId());

        $this->assertSame([$added, $attributes[1], $attributes[0]], $index->getFlattenAttributes());
        $this->assertSame([$before->getId(), $first->getId(), $last->getId()], array_keys($index->getDefinitions()));
    }

    private static function createDefinition(int $position): AttributeDefinition
    {
        $definition = new AttributeDefinition();
        $definition->setPosition($position);

        return $definition;
    }

    private static function createAttribute(AttributeDefinition $definition): Attribute
    {
        $attribute = new Attribute();
        $attribute->setDefinition($definition);

        return $attribute;
    }
}
