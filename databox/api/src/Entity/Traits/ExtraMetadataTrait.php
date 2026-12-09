<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

trait ExtraMetadataTrait
{
    /**
     * @var array<string, mixed>|null
     */
    #[Groups(['_'])]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $extraMetadata = null;

    /**
     * @return array<string, mixed>
     */
    public function getExtraMetadata(): array
    {
        return $this->extraMetadata ?? [];
    }

    /**
     * @param array<string, mixed>|null $extraMetadata
     */
    public function setExtraMetadata(?array $extraMetadata): void
    {
        $this->extraMetadata = $extraMetadata;
    }

    public function addExtraMetadata(string $key, mixed $value): void
    {
        $this->extraMetadata[$key] = $value;
    }
}
