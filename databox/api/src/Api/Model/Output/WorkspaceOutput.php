<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Alchemy\WebhookBundle\Normalizer\WebhookSerializationInterface;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Serializer\FlatOutputInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Collection;
use App\Entity\Core\DiscussionModeEnum;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use Symfony\Component\Serializer\Attribute\Groups;

class WorkspaceOutput extends AbstractUuidOutput implements FlatOutputInterface
{
    use CapabilitiesDTOTrait;
    use CreatedAtDTOTrait;

    /**
     * @var array<string, bool>
     */
    #[Groups([
        '_',
        Workspace::GROUP_LIST,
        Collection::GROUP_LIST,
    ])]
    protected array $capabilities = [];

    #[Groups([
        Workspace::GROUP_LIST,
        Collection::GROUP_LIST,
        Asset::GROUP_LIST,
        WebhookSerializationInterface::DEFAULT_GROUP,
        RenditionDefinition::GROUP_LIST,
        AttributeDefinition::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    private string $name;

    #[Groups([
        Workspace::GROUP_LIST,
        Collection::GROUP_LIST,
        Asset::GROUP_LIST,
        WebhookSerializationInterface::DEFAULT_GROUP,
        RenditionDefinition::GROUP_LIST,
        AttributeDefinition::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    public ?string $displayName = null;

    #[Groups([Workspace::GROUP_LIST])]
    private string $slug;

    #[Groups([Workspace::GROUP_LIST])]
    private bool $public;

    /**
     * @var list<string>|null
     */
    #[Groups([
        Workspace::GROUP_LIST,
        Workspace::GROUP_READ,
    ])]
    private ?array $enabledLocales = null;

    /**
     * @var list<string>|null
     */
    #[Groups([Workspace::GROUP_READ])]
    private ?array $localeFallbacks = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?int $trashRetentionDelay = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?bool $attributeHistoryEnabled = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?int $attributeHistoryRetentionDelay = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?AssetStatusEnum $assetDefaultStatus = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?bool $fileAnalysisRequired = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?DiscussionModeEnum $discussionMode = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?string $exportFileNameTemplate = null;

    /**
     * @var array<string, array<string, mixed>>|null
     */
    #[Groups([Workspace::GROUP_READ])]
    public ?array $translations = null;

    #[Groups([Workspace::GROUP_LIST])]
    public ?string $ownerId = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?UserOutput $owner = null;

    #[Groups([Workspace::GROUP_READ])]
    public ?WorkspaceTermsOutput $terms = null;

    /**
     * Whether the current user still has to sign the workspace
     * Terms & Conditions to access its content.
     */
    #[Groups([
        Workspace::GROUP_LIST,
        Workspace::GROUP_READ,
    ])]
    public ?bool $termsUnsigned = null;

    #[Groups([
        Workspace::GROUP_LIST,
        Workspace::GROUP_READ,
    ])]
    public ?string $logo = null;

    /**
     * Whether the workspace computes the embeddings its assets are
     * searched by visual similarity with (`@similar`).
     */
    #[Groups([
        Workspace::GROUP_LIST,
        Workspace::GROUP_READ,
        Asset::GROUP_LIST,
    ])]
    public ?bool $similarity = null;

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    /**
     * @return list<string>|null
     */
    public function getEnabledLocales(): ?array
    {
        return $this->enabledLocales;
    }

    /**
     * @param list<string>|null $enabledLocales
     */
    public function setEnabledLocales(?array $enabledLocales): void
    {
        $this->enabledLocales = $enabledLocales;
    }

    /**
     * @return list<string>|null
     */
    public function getLocaleFallbacks(): ?array
    {
        return $this->localeFallbacks;
    }

    /**
     * @param list<string>|null $localeFallbacks
     */
    public function setLocaleFallbacks(?array $localeFallbacks): void
    {
        $this->localeFallbacks = $localeFallbacks;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function setPublic(bool $public): void
    {
        $this->public = $public;
    }
}
