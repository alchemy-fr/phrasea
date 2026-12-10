<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Alchemy\WebhookBundle\Normalizer\WebhookSerializationInterface;
use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Profile\Profile;
use Symfony\Component\Serializer\Attribute\Groups;

class ProfileOutput extends AbstractUuidOutput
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
            'editPermissions' => 'boolean',
        ],
    ])]
    #[Groups([Profile::GROUP_LIST, Profile::GROUP_READ])]
    protected array $capabilities = [];

    /**
     * @var ProfileItemOutput[]
     */
    #[Groups([Profile::GROUP_READ])]
    public ?array $items = null;

    /**
     * @phpstan-var array<string, mixed>|null
     */
    #[Groups([Profile::GROUP_READ])]
    public ?array $data = null;

    /**
     * @var ProfileItemOutput[]
     */
    #[Groups([Profile::GROUP_READ])]
    public ?array $facets = null;

    #[Groups([Profile::GROUP_LIST, Profile::GROUP_READ, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?string $name = null;

    #[Groups([Profile::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?string $description = null;

    #[Groups([Profile::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?bool $public = null;

    /**
     * Applied to its readers while they have not chosen a profile.
     */
    #[Groups([Profile::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?bool $defaultProfile = null;

    #[Groups([Profile::GROUP_LIST, Profile::GROUP_READ])]
    public ?UserOutput $owner = null;
}
