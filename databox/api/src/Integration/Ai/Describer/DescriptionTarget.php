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
     * @param bool              $candidates whether the list is too large to be offered: free terms are asked for, to
     *                                      choose the terms offered in a second call (see EntityShortlister)
     */
    public function __construct(
        public AttributeDefinition $definition,
        public string $key,
        public string $language,
        public ?string $locale = null,
        public ?EntityVocabulary $vocabulary = null,
        public bool $candidates = false,
    ) {
    }

    /**
     * The same target, choosing among these terms.
     */
    public function withVocabulary(EntityVocabulary $vocabulary): self
    {
        return new self($this->definition, $this->key, $this->language, $this->locale, $vocabulary);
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
