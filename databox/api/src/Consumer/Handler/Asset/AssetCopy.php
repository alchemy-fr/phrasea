<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Asset;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('heavy')]
final readonly class AssetCopy
{
    /**
     * @param string[]                  $groupsId
     * @param array<string, mixed>      $options
     * @param array<string, mixed>|null $extraMetadata
     */
    public function __construct(
        private string $userId,
        private array $groupsId,
        private string $id,
        private string $destination,
        /**
         * @var string[]
         */
        public array $allowedRenditions,
        private ?bool $link = null,
        private array $options = [],
        private ?array $extraMetadata = null,
    ) {

    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    /**
     * @return string[]
     */
    public function getGroupsId(): array
    {
        return $this->groupsId;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDestination(): string
    {
        return $this->destination;
    }

    public function getLink(): ?bool
    {
        return $this->link;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getExtraMetadata(): ?array
    {
        return $this->extraMetadata;
    }
}
