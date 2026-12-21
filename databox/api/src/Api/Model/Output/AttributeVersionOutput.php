<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\Core\AttributeVersion;
use Symfony\Component\Serializer\Attribute\Groups;

final class AttributeVersionOutput extends AbstractUuidOutput
{
    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $assetId = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $definitionId = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $definitionName = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public bool $multiple = false;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $locale = null;

    /**
     * The values removed by the change, with their metadata (a null value for a text given by "textDiff").
     *
     * @var list<array<string, mixed>>
     */
    #[Groups([AttributeVersion::GROUP_READ])]
    public array $removed = [];

    /**
     * The values added by the change.
     *
     * @var list<string>
     */
    #[Groups([AttributeVersion::GROUP_READ])]
    public array $added = [];

    /**
     * The change of a long text, in parts ("op": "equal", "removed" or "added").
     *
     * @var list<array{op: string, text: string}>|null
     */
    #[Groups([AttributeVersion::GROUP_READ])]
    public ?array $textDiff = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?\DateTimeImmutable $createdAt = null;

    /**
     * The request (and its asynchronous effects) that made the change, see the "correlationId" of the audit log.
     */
    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $operationId = null;

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => ['user', 'oauth_client', 'system', 'anonymous'],
    ])]
    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $actorType = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $userId = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $userName = null;

    #[Groups([AttributeVersion::GROUP_READ])]
    public ?string $clientId = null;

    /**
     * Whether the current user may restore the change (the definition is editable by them).
     */
    #[Groups([AttributeVersion::GROUP_READ])]
    public bool $restorable = false;
}
