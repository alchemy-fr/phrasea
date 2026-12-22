<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use App\Api\Model\Output\UserOutput;
use Symfony\Component\Serializer\Attribute\Groups;

final class AssetAuditBasketOutput
{
    #[Groups(['_'])]
    public string $id;

    #[Groups(['_'])]
    public string $name;

    #[Groups(['_'])]
    public ?UserOutput $owner = null;

    #[Groups(['_'])]
    public bool $archived = false;

    /**
     * When the asset was first added, among its items still in the basket.
     */
    #[Groups(['_'])]
    public ?\DateTimeImmutable $addedAt = null;
}
