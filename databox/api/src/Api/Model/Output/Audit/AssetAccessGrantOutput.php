<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\GroupOutput;
use App\Api\Model\Output\UserOutput;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The permissions a user, a group or everybody holds on an asset from one source.
 */
final class AssetAccessGrantOutput
{
    final public const string PRINCIPAL_USER = 'user';
    final public const string PRINCIPAL_GROUP = 'group';
    final public const string PRINCIPAL_ALL_USERS = 'all_users';
    final public const string PRINCIPAL_ALL_GROUPS = 'all_groups';

    final public const string REASON_OWNER = 'owner';
    final public const string REASON_ACE = 'ace';

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => [self::PRINCIPAL_USER, self::PRINCIPAL_GROUP, self::PRINCIPAL_ALL_USERS, self::PRINCIPAL_ALL_GROUPS],
    ])]
    #[Groups(['_'])]
    public string $principal;

    #[Groups(['_'])]
    public ?UserOutput $user = null;

    #[Groups(['_'])]
    public ?GroupOutput $group = null;

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => [self::REASON_OWNER, self::REASON_ACE],
    ])]
    #[Groups(['_'])]
    public string $reason;

    #[Groups(['_'])]
    public AssetAccessSourceOutput $source;

    /**
     * Among "view", "edit_attributes", "edit", "share", "delete", "owner" and "edit_permissions".
     *
     * @var string[]
     */
    #[Groups(['_'])]
    public array $permissions = [];
}
