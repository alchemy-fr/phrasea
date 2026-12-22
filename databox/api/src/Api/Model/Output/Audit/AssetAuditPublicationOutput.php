<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\UserOutput;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * An Expose publication, as known from the synchronization of a basket: Expose is not queried.
 */
final class AssetAuditPublicationOutput
{
    final public const string STATE_PUBLISHED = 'published';

    /**
     * Set aside by the last synchronization, see $reason.
     */
    final public const string STATE_REFUSED = 'refused';

    /**
     * The asset has no source file.
     */
    final public const string STATE_NOT_PUBLISHED = 'not_published';

    /**
     * The last synchronization set aside more assets than it recorded.
     */
    final public const string STATE_UNKNOWN = 'unknown';

    #[Groups(['_'])]
    public string $id;

    #[Groups(['_'])]
    public ?string $title = null;

    #[Groups(['_'])]
    public ?string $url = null;

    /**
     * The user who synchronized the basket.
     */
    #[Groups(['_'])]
    public ?UserOutput $user = null;

    #[Groups(['_'])]
    public ?\DateTimeImmutable $createdAt = null;

    /**
     * Null when the user may not read the basket.
     */
    #[Groups(['_'])]
    public ?AssetAuditBasketOutput $basket = null;

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => [self::STATE_PUBLISHED, self::STATE_REFUSED, self::STATE_NOT_PUBLISHED, self::STATE_UNKNOWN],
    ])]
    #[Groups(['_'])]
    public string $state = self::STATE_PUBLISHED;

    #[Groups(['_'])]
    public ?string $reason = null;
}
