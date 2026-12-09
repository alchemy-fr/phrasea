<?php

namespace App\Consumer\Handler;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p1')]
final readonly class CommitMessage
{
    /**
     * @param string[]             $files
     * @param array<string, mixed> $form
     * @param array<string, mixed> $options
     */
    public function __construct(
        private string $targetId,
        private string $userId,
        private array $files,
        private array $form,
        private bool $notify = false,
        private ?string $locale = null,
        private array $options = [],
        private ?string $uploadLinkId = null,
    ) {
    }

    public function getTargetId(): string
    {
        return $this->targetId;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    /**
     * @return string[]
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * @return array<string, mixed>
     */
    public function getForm(): array
    {
        return $this->form;
    }

    public function isNotify(): bool
    {
        return $this->notify;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function getUploadLinkId(): ?string
    {
        return $this->uploadLinkId;
    }
}
