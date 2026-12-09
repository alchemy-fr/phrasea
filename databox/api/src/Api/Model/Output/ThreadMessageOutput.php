<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Discussion\Message;
use App\Entity\Discussion\Thread;
use Symfony\Component\Serializer\Attribute\Groups;

class ThreadMessageOutput extends AbstractUuidOutput
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;

    #[Groups([Message::GROUP_READ])]
    public ?Thread $thread = null;

    #[Groups([Message::GROUP_LIST, Message::GROUP_READ])]
    public ?UserOutput $author = null;

    #[Groups([Message::GROUP_LIST, Message::GROUP_READ])]
    public ?string $content = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([Message::GROUP_LIST, Message::GROUP_READ])]
    public ?array $attachments = null;

    /**
     * @var array<string, bool>
     */
    #[ApiProperty(jsonSchemaContext: [
        'type' => 'object',
        'properties' => [
            'edit' => 'boolean',
            'delete' => 'boolean',
        ],
    ])]
    #[Groups([Message::GROUP_LIST, Message::GROUP_READ])]
    public array $capabilities = [];
}
