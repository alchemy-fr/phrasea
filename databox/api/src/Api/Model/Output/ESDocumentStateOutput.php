<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Symfony\Component\Serializer\Attribute\Groups;

final readonly class ESDocumentStateOutput
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        #[Groups(['_'])]
        private array $data,
        #[Groups(['_'])]
        private bool $synced,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    public function getSynced(): bool
    {
        return $this->synced;
    }
}
