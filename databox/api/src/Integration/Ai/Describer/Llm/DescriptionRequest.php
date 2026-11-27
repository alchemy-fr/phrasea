<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

/**
 * A request for a structured description, independent of the provider.
 */
final readonly class DescriptionRequest
{
    /**
     * @param array<string, mixed> $schema    JSON Schema of the expected object
     * @param string|null          $image     binary content of the image
     * @param string|null          $imageType MIME type of the image (image/jpeg, image/png…)
     */
    public function __construct(
        public string $systemPrompt,
        public string $userText,
        public array $schema,
        public int $maxTokens,
        public ?string $image = null,
        public ?string $imageType = null,
    ) {
    }

    public function hasImage(): bool
    {
        return null !== $this->image && null !== $this->imageType;
    }
}
