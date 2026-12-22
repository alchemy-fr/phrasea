<?php

declare(strict_types=1);

namespace App\Elasticsearch\Facet;

use App\Attribute\AttributeInterface;
use App\Attribute\Type\AttributeTypeInterface;
use App\Attribute\Type\BooleanAttributeType;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeInterface;
use App\Elasticsearch\ESFacetInterface;
use App\Entity\Core\AttributeDefinition;

/**
 * The Elasticsearch field aggregated by a facet.
 */
final readonly class FacetField
{
    /**
     * @param string                         $key         the key of the facet: the one of a built-in attribute or of an attribute definition
     * @param string                         $field       the ES field, without the sub-field that is aggregated
     * @param string                         $locale      the locale of the values of the field
     * @param AttributeDefinition[]          $definitions the definitions readable by the user that write into the field, none for a built-in attribute
     * @param BuiltInAttributeInterface|null $builtIn     null for an attribute definition
     */
    public function __construct(
        public string $key,
        public string $field,
        public AttributeTypeInterface $type,
        public string $locale = AttributeInterface::NO_LOCALE,
        public array $definitions = [],
        public ?BuiltInAttributeInterface $builtIn = null,
    ) {
    }

    public function getAggregationField(): string
    {
        $subField = null === $this->builtIn ? $this->type->getAggregationField() : null;

        return $this->field.($subField ? '.'.$subField : '');
    }

    /**
     * Whether the facet lists values that can be searched by their label (neither ranges nor yes/no).
     */
    public function hasSearchableValues(): bool
    {
        return !$this->type instanceof BooleanAttributeType
            && in_array($this->type->getFacetType(), [ESFacetInterface::TYPE_TEXT, ESFacetInterface::TYPE_ENTITY], true);
    }
}
