<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Traits;

use Symfony\Component\Serializer\Attribute\Groups;

trait ExtraMetadataDTOTrait
{
    /**
     * @var array<string, mixed>|null
     */
    #[Groups(['_'])]
    protected ?array $extraMetadata = null;

    /**
     * @return array<string, mixed>|null
     */
    public function getExtraMetadata(): ?array
    {
        return $this->extraMetadata;
    }

    /**
     * @param array<string, mixed>|null $extraMetadata
     */
    public function setExtraMetadata(?array $extraMetadata): void
    {
        $this->extraMetadata = $extraMetadata;
    }
}
