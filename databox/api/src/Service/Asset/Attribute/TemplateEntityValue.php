<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Attribute\AttributeInterface;
use App\Entity\Core\AttributeEntity;

/**
 * The value of an entity attribute in a template (`attr.<slug>`): printed as the entity ID, as
 * the attribute stores it, it also gives its label (`value`) and reaches the ancestors of a
 * hierarchical entity.
 */
final readonly class TemplateEntityValue implements \Stringable
{
    /**
     * @param string $locale the locale of the template being resolved
     */
    public function __construct(
        private AttributeEntity $entity,
        private string $locale,
    ) {
    }

    /**
     * The label of the entity: its translation in the locale of the template (or its language,
     * `fr` for `fr_FR`), otherwise its base value.
     */
    public function getValue(): ?string
    {
        $translations = $this->entity->getTranslations() ?? [];
        if (!empty($translations) && AttributeInterface::NO_LOCALE !== $this->locale) {
            $locale = LocaleUtil::getBestLocale(array_keys($translations), [$this->locale]);
            if (null !== $locale && !empty($translations[$locale])) {
                return $translations[$locale];
            }
        }

        return $this->entity->getValue();
    }

    /**
     * The entity $levels levels above this one (1: the parent, 2: the grand-parent…; 0: the entity
     * itself). Above the top level gives null, or with $cap the top level.
     */
    public function ancestor(int $levels, bool $cap = false): ?self
    {
        return $this->atDepth($this->entity->getHierarchyDepth() - $levels, $cap);
    }

    /**
     * The entity of the absolute level $depth in the path of this one (0: the top level; its own
     * depth: the entity itself). Deeper than the entity gives null, or with $cap the entity itself.
     */
    public function level(int $depth, bool $cap = false): ?self
    {
        return $this->atDepth($depth, $cap);
    }

    /**
     * The entity of the path at a depth, the entity itself included; a depth outside the path is
     * capped to its ends with $cap. Null on an empty level (placeholder), which is never the value of
     * an attribute.
     */
    private function atDepth(int $target, bool $cap): ?self
    {
        $entityDepth = $this->entity->getHierarchyDepth();
        if ($target > $entityDepth || $target < 0) {
            if (!$cap) {
                return null;
            }
            $target = max(0, min($target, $entityDepth));
        }
        if ($target === $entityDepth) {
            return $this;
        }

        $ancestor = $this->entity->getParent();
        while (null !== $ancestor && $ancestor->getHierarchyDepth() > $target) {
            $ancestor = $ancestor->getParent();
        }

        if (null === $ancestor || $ancestor->getHierarchyDepth() !== $target || $ancestor->isPlaceholder()) {
            return null;
        }

        return new self($ancestor, $this->locale);
    }

    public function __toString(): string
    {
        return (string) $this->entity->getId();
    }
}
