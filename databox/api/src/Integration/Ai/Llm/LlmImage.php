<?php

declare(strict_types=1);

namespace App\Integration\Ai\Llm;

/**
 * An image sent to the model.
 */
final readonly class LlmImage
{
    /**
     * @param string      $data  binary content of the image
     * @param string      $type  MIME type of the image (image/jpeg, image/png…)
     * @param string|null $label text sent right before the image, telling the model what it is
     */
    public function __construct(
        public string $data,
        public string $type,
        public ?string $label = null,
    ) {
    }

    public function hasLabel(): bool
    {
        return null !== $this->label && '' !== trim($this->label);
    }
}
