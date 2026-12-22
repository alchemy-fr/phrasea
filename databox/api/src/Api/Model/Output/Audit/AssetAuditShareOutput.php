<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\UserOutput;
use Symfony\Component\Serializer\Attribute\Groups;

final class AssetAuditShareOutput
{
    final public const string STATUS_ACTIVE = 'active';
    final public const string STATUS_DISABLED = 'disabled';
    final public const string STATUS_NOT_STARTED = 'not_started';
    final public const string STATUS_EXPIRED = 'expired';

    #[Groups(['_'])]
    public string $id;

    #[Groups(['_'])]
    public ?string $name = null;

    #[Groups(['_'])]
    public ?UserOutput $owner = null;

    #[Groups(['_'])]
    public ?\DateTimeImmutable $createdAt = null;

    #[Groups(['_'])]
    public ?\DateTimeImmutable $startsAt = null;

    #[Groups(['_'])]
    public ?\DateTimeImmutable $expiresAt = null;

    #[Groups(['_'])]
    public bool $hasPassword = false;

    #[Groups(['_'])]
    public int $assetCount = 0;

    /**
     * The names of the renditions the link is limited to (see $renditionsRestricted).
     *
     * @var string[]
     */
    #[Groups(['_'])]
    public array $renditionDefinitions = [];

    #[Groups(['_'])]
    public bool $renditionsRestricted = false;

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => [self::STATUS_ACTIVE, self::STATUS_DISABLED, self::STATUS_NOT_STARTED, self::STATUS_EXPIRED],
    ])]
    #[Groups(['_'])]
    public string $status = self::STATUS_ACTIVE;

    /**
     * Whether the link serves the asset: a trashed or quarantined asset stays in the share without being served.
     */
    #[Groups(['_'])]
    public bool $delivered = false;

    /**
     * The link, which holds the token of the share: only for the users allowed to read the share.
     */
    #[Groups(['_'])]
    public ?string $url = null;
}
