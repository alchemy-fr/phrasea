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

    /**
     * The definitions are ordered by position when read, not each time one is added.
     */
    private bool $sorted = true;

    public function addAttribute(Attribute $attribute): void
    {
        $definition = $attribute->getDefinition();
        $definitionId = $definition->getId();
        if (!isset($this->definitions[$definitionId])) {
            $this->definitions[$definitionId] = new DefinitionIndex($definition);
            $this->sorted = false;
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
        $this->sort();

        return $this->definitions;
    }

    /**
     * @return Attribute[]
     */
    public function getFlattenAttributes(): array
    {
        $this->sort();
        $arrays = array_values(array_map(fn (DefinitionIndex $definitionIndex): array => $definitionIndex->getFlattenAttributes(), $this->definitions));

        return array_merge(...$arrays);
    }

    private function sort(): void
    {
        if ($this->sorted) {
            return;
        }

        // A stable sort: the definitions sharing a position stay in the order they were added
        uasort($this->definitions, static fn (DefinitionIndex $a, DefinitionIndex $b): int => $a->getDefinition()->getPosition() <=> $b->getDefinition()->getPosition());
        $this->sorted = true;
    }
}
