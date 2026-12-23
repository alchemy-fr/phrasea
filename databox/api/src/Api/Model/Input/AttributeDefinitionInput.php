<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\EntityList;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Validator\TwigConstraint;
use App\Validator\ValidAttributeTypeConstraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class AttributeDefinitionInput
{
    /**
     * @var Workspace|null
     */
    public $workspace;

    /**
     * @var AttributePolicy|null
     */
    public $policy;

    /**
     * Target definition by name. Or use $definition.
     *
     * @var string|null
     */
    public $name;

    /**
     * @var string|null
     */
    #[ValidAttributeTypeConstraint]
    public $type;

    /**
     * Reindex the assets holding values of the definition after a type change (default true).
     * Without it, the values stay under the search field of the former type until the next full reindex.
     */
    public ?bool $reindexAssets = null;

    /**
     * @var EntityList|null
     */
    public $entityList;

    /**
     * Lowest depth of the entity list hierarchy whose entities the attribute accepts; null: open bound.
     * Left unset (not sent), the bound is kept. Both bounds null unbind the attribute.
     */
    #[Assert\PositiveOrZero]
    public ?int $entityHierarchyDepthMin;

    /**
     * Deepest depth of the entity list hierarchy whose entities the attribute accepts; null: open bound.
     * Left unset (not sent), the bound is kept.
     */
    #[Assert\PositiveOrZero]
    public ?int $entityHierarchyDepthMax;

    /**
     * Shortest length (in characters) of a value, for the text, textarea and keyword types; null: no bound.
     * Left unset (not sent), the bound is kept.
     */
    public ?int $minLength;

    /**
     * Longest length (in characters) of a value, for the text, textarea and keyword types; null: no bound.
     * Left unset (not sent), the bound is kept.
     */
    public ?int $maxLength;

    /**
     * Lowest value, for the number, duration and filesize types (in their raw unit); null: no bound.
     * Left unset (not sent), the bound is kept.
     */
    public ?float $minValue;

    /**
     * Highest value, for the number, duration and filesize types (in their raw unit); null: no bound.
     * Left unset (not sent), the bound is kept.
     */
    public ?float $maxValue;

    /**
     * Lowest number of values (per locale) of a multiple attribute; null: no bound.
     * 1 or more makes the attribute mandatory. Left unset (not sent), the bound is kept.
     */
    public ?int $minEntries;

    /**
     * Highest number of values (per locale) of a multiple attribute; null: no bound.
     * Left unset (not sent), the bound is kept.
     */
    public ?int $maxEntries;

    /**
     * @var string
     */
    public $fileType;

    public ?bool $fillFromName = null;

    public ?int $namePriority = null;

    /**
     * Instructions given to the AI describer integration to fill this attribute. Empty to remove them.
     */
    #[Assert\Length(max: 4000)]
    public ?string $aiPrompt = null;

    /**
     * Whether the attribute gives the asset its name (title): enabling it without a namePriority sets the priority to 0,
     * disabling it clears the priority.
     */
    public ?bool $useAsName = null;

    /**
     * @var bool
     */
    public $searchable;

    /**
     * @var bool
     */
    public $enabled;

    /**
     * @var bool
     */
    public $suggest;

    /**
     * Whether the GUI lets users draw annotations on the asset for a value of this attribute.
     */
    public ?bool $annotationsEnabled = null;

    /**
     * @var bool
     */
    public $facetEnabled;

    /**
     * @var bool
     */
    public $sortable;

    /**
     * @var bool
     */
    public $translatable;

    /**
     * @var bool
     */
    public $multiple;

    /**
     * @var bool
     */
    public $editableInGui;

    /**
     * @var bool
     */
    public $editable;

    /**
     * @var bool
     */
    public $allowInvalid;

    /**
     * @var int
     */
    public $searchBoost;

    /**
     * Language-indexed fallbacks.
     * i.e: {"en":"English fallback","fr":"Valeur par défaut en français"}.
     *
     * @var string[]
     */
    #[Assert\All([
        new TwigConstraint(),
    ])]
    public $fallback;

    /**
     * Language-indexed Twig templates resolved to initialize the attribute.
     *
     * @var string[]
     */
    #[Assert\All([
        new TwigConstraint(),
    ])]
    public $initialValues;

    /**
     * Ordered list of metadata tag names to read to initialize the attribute (first found wins).
     *
     * @var string[]|null
     */
    public ?array $readFromMetadata = null;

    /**
     * List of metadata tag names into which the attribute value is written on export.
     *
     * @var string[]|null
     */
    public ?array $writeMetadata = null;

    /**
     * Restricts the renditions the attribute is written into. Empty (or null) means all of them.
     *
     * @var RenditionDefinition[]|null
     */
    public ?array $writeMetadataRenditions = null;

    /**
     * @var string|null
     */
    public $key;

    /**
     * @var array<string, mixed>|null
     */
    public $labels;

    /**
     * @var int
     */
    public $position;

    /**
     * @var array<string, array<string, string|null>>|null
     */
    public ?array $translations = null;

    public ?int $target = null;

    public function isProvided(string $property): bool
    {
        return (new \ReflectionProperty($this, $property))->isInitialized($this);
    }

    #[Assert\Callback()]
    public function validate(ExecutionContextInterface $context): void
    {
        if (EntityAttributeType::NAME === $this->type && !$this->entityList) {
            $context
                ->buildViolation('Missing entity list')
                ->atPath('entityList')
                ->addViolation();
        }
    }
}
