<?php

declare(strict_types=1);

namespace App\Model;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Api\DTO\Input\DownloadUrlInput;
use App\Api\Processor\DownloadUrlProcessor;
use App\Entity\Target;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'download',
    operations: [
        new Post(
            input: DownloadUrlInput::class,
            processor: DownloadUrlProcessor::class,
        ),
    ])]
class DownloadUrl
{
    private ?string $url = null;

    /** @var array<string, mixed>|null */
    private ?array $data = null;
    /** @var array<string, mixed>|null */
    private ?array $formData = null;

    #[Assert\NotNull]
    private ?Target $target = null;

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getData(): ?array
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public function setData(?array $data): void
    {
        $this->data = $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFormData(): ?array
    {
        return $this->formData;
    }

    /**
     * @param array<string, mixed>|null $formData
     */
    public function setFormData(?array $formData): void
    {
        $this->formData = $formData;
    }

    public function getTarget(): ?Target
    {
        return $this->target;
    }

    public function setTarget(?Target $target): void
    {
        $this->target = $target;
    }
}
