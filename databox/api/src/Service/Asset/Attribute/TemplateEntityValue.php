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
     * An ancestor of the entity: a positive (or zero) depth is absolute in its path (0: the top
     * level), a negative one is relative to the entity (-1: the parent). A depth outside the path
     * (above the top level, the entity itself or deeper) gives null, or with $cap the top level or
     * the entity. Null on an empty level (placeholder), which is never the value of an attribute.
     */
    public function parentEntity(int $depth, bool $cap = false): ?self
    {
        $entityDepth = $this->entity->getHierarchyDepth();
        $target = $depth >= 0 ? $depth : $entityDepth + $depth;
        if ($target >= $entityDepth) {
            return $cap ? $this : null;
        }
        if ($target < 0) {
            if (!$cap) {
                return null;
            }
            $target = 0;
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
