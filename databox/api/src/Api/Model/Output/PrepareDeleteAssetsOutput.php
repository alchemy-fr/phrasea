<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use Symfony\Component\Serializer\Attribute\Groups;

final readonly class PrepareDeleteAssetsOutput
{
    /**
     * @phpstan-param list<Collection> $collections
     */
    public function __construct(
        private bool $canDelete,
        private array $collections,
        private int $shareCount,
    ) {
    }

    /**
     * @phpstan-return list<Collection>
     */
    #[Groups([Asset::GROUP_LIST])]
    public function getCollections(): array
    {
        return $this->collections;
    }

    #[Groups([Asset::GROUP_LIST])]
    public function isCanDelete(): bool
    {
        return $this->canDelete;
    }

    #[Groups([Asset::GROUP_LIST])]
    public function getShareCount(): int
    {
        return $this->shareCount;
    }
}
