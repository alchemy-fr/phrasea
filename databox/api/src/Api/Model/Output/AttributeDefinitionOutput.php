<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Api\Serializer\CacheableEmbeddedOutputInterface;
use App\Api\Serializer\FlatOutputInterface;
use App\Attribute\Type\TextAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\EntityList;
use App\Entity\Core\Share;
use App\Entity\Core\Workspace;
use Symfony\Component\Serializer\Attribute\Groups;

class AttributeDefinitionOutput extends AbstractUuidOutput implements CacheableEmbeddedOutputInterface, FlatOutputInterface
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?Workspace $workspace = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $enabled = true;

    #[Groups([AttributeDefinition::GROUP_LIST, AttributeDefinition::GROUP_READ])]
    public ?AttributePolicy $policy = null;

    #[Groups([Asset::GROUP_LIST, Asset::GROUP_READ, AttributeDefinition::GROUP_LIST, Attribute::GROUP_LIST, Share::GROUP_PUBLIC_READ, EntityList::GROUP_READ, EntityList::GROUP_LIST])]
    public ?string $name = null;

    #[Groups([Asset::GROUP_LIST, Asset::GROUP_READ, AttributeDefinition::GROUP_LIST, Attribute::GROUP_LIST, Share::GROUP_PUBLIC_READ, EntityList::GROUP_READ, EntityList::GROUP_LIST])]
    public ?string $displayName = null;

    #[Groups([Asset::GROUP_LIST, Asset::GROUP_READ, AttributeDefinition::GROUP_LIST, Attribute::GROUP_LIST])]
    public ?string $slug = null;

    #[Groups([Asset::GROUP_LIST, Asset::GROUP_READ, AttributeDefinition::GROUP_LIST, Attribute::GROUP_LIST])]
    public ?string $searchSlug = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?string $fileType = null;

    #[Groups([AttributeDefinition::GROUP_LIST, Asset::GROUP_LIST, Asset::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public string $type = TextAttributeType::NAME;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?EntityList $entityList = null;

    #[Groups([AttributeDefinition::GROUP_LIST, Asset::GROUP_LIST, Asset::GROUP_READ])]
    public ?int $entityHierarchyDepthMin = null;

    #[Groups([AttributeDefinition::GROUP_LIST, Asset::GROUP_LIST, Asset::GROUP_READ])]
    public ?int $entityHierarchyDepthMax = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $searchable = true;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $sortable = true;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $suggest = false;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $annotationsEnabled = false;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $facetEnabled = false;

    #[Groups([AttributeDefinition::GROUP_LIST, Asset::GROUP_LIST, Asset::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public bool $translatable = false;

    #[Groups([AttributeDefinition::GROUP_LIST, Asset::GROUP_LIST, Asset::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public bool $multiple = false;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public bool $allowInvalid = false;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?int $searchBoost = null;

    /**
     * Resolve this template (TWIG syntax) if no user value provided.
     *
     * @var array<string, string|null>|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?array $fallback = null;

    /**
     * Language-indexed Twig templates resolved to create initial attribute value(s).
     *
     * @var array<string, string|null>|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?array $initialValues = null;

    /**
     * Ordered list of metadata tag names read to initialize the attribute (first found wins).
     *
     * @var string[]|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?array $readFromMetadata = null;

    /**
     * List of metadata tag names into which the attribute value is written on export.
     *
     * @var string[]|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?array $writeMetadata = null;

    /**
     * IRIs of the renditions the attribute is written into. Empty means all of them.
     *
     * @var string[]
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public array $writeMetadataRenditions = [];

    /**
     * Unique key by workspace. Used to prevent duplicates.
     */
    public ?string $key = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups([AttributeDefinition::GROUP_READ])]
    public ?array $labels = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public int $position = 0;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?bool $editable = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?bool $editableInGui = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?bool $fillFromName = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?int $namePriority = null;

    /**
     * Instructions given to the AI describer integration to fill this attribute.
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?string $aiPrompt = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?bool $useAsName = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?bool $required = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?int $minLength = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?int $maxLength = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?float $minValue = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?float $maxValue = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?int $minEntries = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?int $maxEntries = null;

    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?bool $canEdit = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST])]
    public ?array $lastErrors = null;

    /**
     * @return list<string>|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST, Share::GROUP_PUBLIC_READ])]
    public function getLocales(): ?array
    {
        if ($this->translatable) {
            return $this->workspace->getEnabledLocales();
        }

        return null;
    }

    /**
     * @var array<string, array<string, mixed>>|null
     */
    #[Groups([AttributeDefinition::GROUP_LIST, AttributeDefinition::GROUP_READ])]
    public ?array $translations = null;

    #[Groups([AttributeDefinition::GROUP_LIST, AttributeDefinition::GROUP_READ])]
    public ?int $target = null;

    /**
     * Operation task copying the values of the original, in the response of a duplication with "copyValues" only.
     */
    #[Groups([AttributeDefinition::GROUP_READ])]
    public ?string $valuesCopyTaskId = null;

    /**
     * Operation task checking the values of the assets against the limits, in the response of "revalidate-values" only.
     */
    #[Groups([AttributeDefinition::GROUP_READ])]
    public ?string $valuesRevalidationTaskId = null;
}
