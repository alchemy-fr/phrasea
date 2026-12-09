<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Alchemy\WebhookBundle\Normalizer\WebhookSerializationInterface;
use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\SavedSearch\SavedSearch;
use Symfony\Component\Serializer\Attribute\Groups;

class SavedSearchOutput extends AbstractUuidOutput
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
            'manageAutomations' => 'boolean',
        ],
    ])]
    #[Groups([SavedSearch::GROUP_LIST, SavedSearch::GROUP_READ])]
    protected array $capabilities = [];

    #[Groups([SavedSearch::GROUP_LIST, SavedSearch::GROUP_READ, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?string $name = null;

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'integer',
        'enum' => [0, 1, 2],
    ])]
    #[Groups([SavedSearch::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    public ?int $privacy = null;

    #[Groups([SavedSearch::GROUP_READ])]
    public ?UserOutput $owner = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups([SavedSearch::GROUP_LIST, SavedSearch::GROUP_READ])]
    public ?array $data = null;
}
