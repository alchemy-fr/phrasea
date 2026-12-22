<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Who may access an asset, and where each access comes from.
 */
final class AssetAccessOutput
{
    /**
     * The widest privacy among the asset and the collections and stories opening it (see WorkspaceItemPrivacyInterface).
     */
    #[Groups(['_'])]
    public int $privacy = 0;

    #[Groups(['_'])]
    public AssetAccessSourceOutput $privacySource;

    #[Groups(['_'])]
    public AssetAccessConditionsOutput $conditions;

    /**
     * @var AssetAccessGrantOutput[]
     */
    #[Groups(['_'])]
    public array $grants = [];
}
