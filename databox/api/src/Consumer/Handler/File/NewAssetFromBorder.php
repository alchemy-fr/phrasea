<?php

declare(strict_types=1);

namespace App\Consumer\Handler\File;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p1')]
final readonly class NewAssetFromBorder
{
    /**
     * @param string[]                  $collectionIds
     * @param array<string, mixed>|null $formData
     * @param array<string, mixed>|null $relationExtraMetadata
     */
    public function __construct(
        private string $userId,
        private string $fileId,
        private array $collectionIds,
        private ?string $name = null,
        private ?string $filename = null,
        private ?array $formData = null,
        private ?string $locale = null,
        private ?array $relationExtraMetadata = null,
    ) {
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getFileId(): string
    {
        return $this->fileId;
    }

    /**
     * @return string[]
     */
    public function getCollectionIds(): array
    {
        return $this->collectionIds;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getFilename(): ?string
    {
        return $this->filename;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFormData(): ?array
    {
        return $this->formData;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRelationExtraMetadata(): ?array
    {
        return $this->relationExtraMetadata;
    }
}
