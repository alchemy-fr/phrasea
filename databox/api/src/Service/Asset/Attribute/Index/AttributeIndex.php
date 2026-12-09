<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute\Index;

use App\Entity\Core\Attribute;

final class AttributeIndex
{
    /**
     * @var DefinitionIndex[]
     */
    private array $definitions = [];

    public function addAttribute(Attribute $attribute): void
    {
        $definition = $attribute->getDefinition();
        $definitionId = $definition->getId();
        if (!isset($this->definitions[$definitionId])) {
            $this->definitions[$definitionId] = new DefinitionIndex($definition);

            uasort($this->definitions, fn (DefinitionIndex $a, DefinitionIndex $b) => $a->getDefinition()->getPosition() <=> $b->getDefinition()->getPosition());
        }
        $this->definitions[$definitionId]->addAttribute($attribute);
    }

    public function removeDefinition(string $definitionId): void
    {
        unset($this->definitions[$definitionId]);
    }

    public function getAttribute(string $definitionId, string $locale): ?Attribute
    {
        if (!isset($this->definitions[$definitionId])) {
            return null;
        }

        return $this->definitions[$definitionId]->getAttribute($locale);
    }

    /**
     * @return Attribute[]|null
     */
    public function getAttributes(string $definitionId, string $locale): ?array
    {
        if (!isset($this->definitions[$definitionId])) {
            return null;
        }

        return $this->definitions[$definitionId]->getAttributes($locale);
    }

    /**
     * @return DefinitionIndex[]
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * @return Attribute[]
     */
    public function getFlattenAttributes(): array
    {
        $arrays = array_values(array_map(fn (DefinitionIndex $definitionIndex): array => $definitionIndex->getFlattenAttributes(), $this->definitions));

        return array_merge(...$arrays);
    }
}
