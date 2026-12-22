<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use ApiPlatform\Metadata\ApiProperty;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The object an access to an asset comes from.
 */
final class AssetAccessSourceOutput
{
    final public const string TYPE_ASSET = 'asset';
    final public const string TYPE_COLLECTION = 'collection';
    final public const string TYPE_STORY = 'story';
    final public const string TYPE_WORKSPACE = 'workspace';

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => [self::TYPE_ASSET, self::TYPE_COLLECTION, self::TYPE_STORY, self::TYPE_WORKSPACE],
    ])]
    #[Groups(['_'])]
    public string $type;

    /**
     * Null, as the name, when the user may not read the object (see $hidden).
     */
    #[Groups(['_'])]
    public ?string $id = null;

    #[Groups(['_'])]
    public ?string $name = null;

    #[Groups(['_'])]
    public bool $hidden = false;
}
