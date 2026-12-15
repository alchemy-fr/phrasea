<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute;

use App\Attribute\AttributeInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Service\Asset\Attribute\Index\AttributeIndex;

final class DynamicAttributeBag
{
    /**
     * @var callable(AttributeDefinition): list<Attribute>
     */
    private $resolve;

    /**
     * @var string[]
     */
    private readonly array $locales;

    private readonly string $locale;

    /**
     * @param array<string, AttributeDefinition>             $definitions
     * @param callable(AttributeDefinition): list<Attribute> $resolve
     * @param string[]                                       $parentDefinitions
     * @param \Closure(string): ?AttributeEntity             $loadEntity        loads the entity an entity attribute value refers to
     */
    public function __construct(
        private readonly AttributeIndex $attributes,
        private readonly array $definitions,
        callable $resolve,
        string $locale,
        private readonly array $parentDefinitions,
        private readonly \Closure $loadEntity,
    ) {
        $this->resolve = $resolve;
        $this->locale = $locale;
        $this->locales = array_unique([$locale, AttributeInterface::NO_LOCALE]);
    }

    /**
     * The values of an entity definition are TemplateEntityValue (printed as the ID): a template reads
     * their label with `attr.<slug>.value` and reaches their ancestors with `attr.<slug>.ancestor(n)` or `attr.<slug>.level(n)`.
     *
     * @param array<mixed> $args
     *
     * @return string|TemplateEntityValue|list<string|TemplateEntityValue|null>|null
     */
    public function __call(string $name, array $args): string|array|TemplateEntityValue|null
    {
        $def = $this->definitions[$name] ?? null;
        if (null === $def) {
            return null;
        }

        $defId = $def->getId();
        if (in_array($defId, $this->parentDefinitions, true)) {
            throw new \RuntimeException(sprintf('Circular reference detected for attribute definition "%s"', $def->getSlug()));
        }

        $isMultiple = $def->isMultiple();

        if ($isMultiple) {
            $values = [];
            foreach ($this->locales as $l) {
                if (null !== $attrs = $this->attributes->getAttributes($defId, $l)) {
                    foreach ($attrs as $attr) {
                        $values[] = $attr->getValue();
                    }
                }
            }
            if (!empty($values)) {
                return $this->wrapValues($def, $values);
            }
        } else {
            foreach ($this->locales as $l) {
                if (null !== $attr = $this->attributes->getAttribute($defId, $l)) {
                    return $this->wrapValue($def, $attr->getValue());
                }
            }
        }

        $resolve = $this->resolve;
        /** @var Attribute[] $attributes */
        $attributes = $resolve($def);

        if ($isMultiple) {
            return $this->wrapValues($def, array_map(fn (Attribute $attr): ?string => $attr->getValue(), $attributes));
        }

        $attribute = array_first($attributes);

        return $attribute instanceof Attribute ? $this->wrapValue($def, $attribute->getValue()) : null;
    }

    /**
     * @param list<?string> $values
     *
     * @return list<string|TemplateEntityValue|null>
     */
    private function wrapValues(AttributeDefinition $definition, array $values): array
    {
        return array_map(fn (?string $value): string|TemplateEntityValue|null => $this->wrapValue($definition, $value), $values);
    }

    /**
     * An entity value is wrapped when its entity exists, otherwise (invalid value) kept as is.
     */
    private function wrapValue(AttributeDefinition $definition, ?string $value): string|TemplateEntityValue|null
    {
        if (null === $value || EntityAttributeType::NAME !== $definition->getType()) {
            return $value;
        }

        $entity = ($this->loadEntity)($value);

        return $entity instanceof AttributeEntity ? new TemplateEntityValue($entity, $this->locale) : $value;
    }
}
