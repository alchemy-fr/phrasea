<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use App\Entity\Core\AttributeDefinition;

/**
 * A value the model is asked for: an attribute, in one locale when it is translatable.
 */
final readonly class DescriptionTarget
{
    /**
     * @param string            $key        property of the answered object
     * @param string            $language   language the value is written in
     * @param string|null       $locale     locale of the value, null when the attribute is not translatable
     * @param ?EntityVocabulary $vocabulary terms of an "entity" attribute
     */
    public function __construct(
        public AttributeDefinition $definition,
        public string $key,
        public string $language,
        public ?string $locale = null,
        public ?EntityVocabulary $vocabulary = null,
    ) {
    }

    public function isMultiple(): bool
    {
        return $this->definition->isMultiple();
    }

    public function getType(): string
    {
        return (string) $this->definition->getType();
    }
}
