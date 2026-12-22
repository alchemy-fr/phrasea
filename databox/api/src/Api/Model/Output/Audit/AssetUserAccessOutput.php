<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\UserOutput;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What a given user may do on an asset, decided as if they were signed in.
 */
final class AssetUserAccessOutput
{
    /**
     * The workspace is not readable.
     */
    final public const string DENIAL_WORKSPACE = 'workspace';

    /**
     * The terms of the workspace are not accepted.
     */
    final public const string DENIAL_TERMS = 'terms';

    /**
     * An attribute filter rule hides the asset.
     */
    final public const string DENIAL_ATTRIBUTE_FILTER = 'attribute_filter';

    final public const string DENIAL_DELETED = 'deleted';
    final public const string DENIAL_QUARANTINE = 'quarantine';

    /**
     * Neither the privacy nor any grant opens the asset.
     */
    final public const string DENIAL_NO_GRANT = 'no_grant';

    #[Groups(['_'])]
    public ?UserOutput $user = null;

    /**
     * False when the user cannot sign in (disabled, removed or without access to the application):
     * nothing is decided then.
     */
    #[Groups(['_'])]
    public bool $available = true;

    #[Groups(['_'])]
    public bool $admin = false;

    /**
     * Whether each permission is granted, null when the user is not available.
     *
     * @phpstan-var array<string, bool>|null
     */
    #[ApiProperty(jsonSchemaContext: [
        'type' => 'object',
        'additionalProperties' => ['type' => 'boolean'],
    ])]
    #[Groups(['_'])]
    public ?array $permissions = null;

    /**
     * Why the asset is not readable: "workspace", "terms", "attribute_filter", "deleted", "quarantine" or "no_grant".
     *
     * @var string[]
     */
    #[Groups(['_'])]
    public array $denials = [];
}
