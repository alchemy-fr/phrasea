<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Alchemy\WebhookBundle\Normalizer\WebhookSerializationInterface;
use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Basket\Basket;
use Symfony\Component\Serializer\Attribute\Groups;

class BasketOutput extends AbstractUuidOutput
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
            'edit' => 'boolean',
            'delete' => 'boolean',
            'share' => 'boolean',
            'editPermissions' => 'boolean',
        ],
    ])]
    #[Groups([Basket::GROUP_LIST, Basket::GROUP_READ])]
    protected array $capabilities = [];

    /**
     * @var AssetOutput[]
     */
    #[Groups([Basket::GROUP_LIST, Basket::GROUP_READ])]
    protected ?array $assets = null;

    #[Groups([Basket::GROUP_LIST, Basket::GROUP_READ, WebhookSerializationInterface::DEFAULT_GROUP])]
    private ?string $name = null;

    #[Groups([Basket::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?string $description = null;

    #[Groups([Basket::GROUP_READ, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?int $assetCount = null;

    #[Groups([Basket::GROUP_LIST, Basket::GROUP_READ])]
    private ?string $nameHighlight = null;

    #[Groups([Basket::GROUP_LIST, Basket::GROUP_READ])]
    public ?string $descriptionHighlight = null;

    #[Groups([Basket::GROUP_READ])]
    public ?UserOutput $owner = null;

    #[Groups([Basket::GROUP_LIST, Basket::GROUP_READ])]
    public bool $isArchived = false;

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    /**
     * @param array<string, bool> $capabilities
     */
    public function setCapabilities(array $capabilities): void
    {
        $this->capabilities = $capabilities;
    }

    /**
     * @return AssetOutput[]|null
     */
    public function getAssets(): ?array
    {
        return $this->assets;
    }

    /**
     * @param AssetOutput[]|null $assets
     */
    public function setAssets(?array $assets): void
    {
        $this->assets = $assets;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getNameHighlight(): ?string
    {
        return $this->nameHighlight;
    }

    public function setNameHighlight(?string $nameHighlight): void
    {
        $this->nameHighlight = $nameHighlight;
    }

    public function getOwner(): ?UserOutput
    {
        return $this->owner;
    }

    public function setOwner(?UserOutput $owner): void
    {
        $this->owner = $owner;
    }

    public function isArchived(): bool
    {
        return $this->isArchived;
    }
}
