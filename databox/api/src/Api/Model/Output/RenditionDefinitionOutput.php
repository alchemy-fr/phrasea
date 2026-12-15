<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\RenditionPolicy;
use App\Entity\Core\Workspace;
use Symfony\Component\Serializer\Attribute\Groups;

class RenditionDefinitionOutput extends AbstractUuidOutput
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;
    use CapabilitiesDTOTrait;

    /**
     * @var array<string, bool>
     */
    #[ApiProperty(jsonSchemaContext: [
        'type' => 'object',
        'properties' => [
            'share' => 'boolean',
        ],
    ])]
    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    protected array $capabilities = [];

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?Workspace $workspace = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public self|RenditionDefinition|null $parent = null;

    #[Groups([
        RenditionDefinition::GROUP_LIST,
        RenditionDefinition::GROUP_READ,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    public ?string $name = null;

    #[Groups([
        RenditionDefinition::GROUP_LIST,
        RenditionDefinition::GROUP_READ,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    public ?string $displayName = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?RenditionPolicy $policy = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public bool $download;

    #[Groups([
        RenditionDefinition::GROUP_LIST,
        RenditionDefinition::GROUP_READ,
        AssetRendition::GROUP_READ,
        AssetRendition::GROUP_LIST,
    ])]
    public bool $substitutable;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public bool $writeMetadata;

    /**
     * @var array<string, string>|null
     */
    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?array $metadata = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups([RenditionDefinition::GROUP_READ])]
    public ?array $labels = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?int $buildMode = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $useAsSource = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $useAsMain = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $useAsPreview = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $useAsThumbnail = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $useAsAnimatedThumbnail = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $buildFirst = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?bool $enabled = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?array $lastErrors = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?string $definition = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?int $priority = null;

    /**
     * @var array<string, array<string, mixed>>|null
     */
    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?array $translations = null;

    #[Groups([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ])]
    public ?int $target = null;
}
