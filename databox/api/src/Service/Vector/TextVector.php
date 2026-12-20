<?php

declare(strict_types=1);

namespace App\Service\Vector;

/**
 * The embedding of a text, comparable to the image embeddings computed by the same model only.
 */
final readonly class TextVector
{
    /**
     * @param float[] $vector
     */
    public function __construct(
        public array $vector,
        public string $model,
    ) {
    }
}
