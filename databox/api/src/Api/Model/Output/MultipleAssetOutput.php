<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiResource;
use App\Entity\Core\Asset;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource]
class MultipleAssetOutput
{
    /**
     * @var AssetOutput[]
     *
     * @phpstan-var list<Asset>
     */
    #[Groups([Asset::GROUP_LIST])]
    public array $assets = [];
}
