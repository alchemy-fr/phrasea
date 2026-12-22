<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Where an asset is distributed and who may see it.
 */
final class AssetAuditOutput
{
    /**
     * Every share link holding the asset.
     *
     * @var AssetAuditShareOutput[]
     */
    #[Groups(['_'])]
    public array $shares = [];

    /**
     * The baskets holding the asset the user may read.
     *
     * @var AssetAuditBasketOutput[]
     */
    #[Groups(['_'])]
    public array $baskets = [];

    /**
     * The number of the other baskets holding the asset.
     */
    #[Groups(['_'])]
    public int $hiddenBasketCount = 0;

    /**
     * The Expose publications synchronized with a basket holding the asset, readable or not.
     *
     * @var AssetAuditPublicationOutput[]
     */
    #[Groups(['_'])]
    public array $publications = [];

    #[Groups(['_'])]
    public AssetAccessOutput $access;

    /**
     * Days the audit log entries are kept, 0 when they are kept forever.
     */
    #[Groups(['_'])]
    public int $retentionDays = 0;
}
