<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use App\Entity\Core\AttributeEntity;

/**
 * The validated values of an asset similar to the one described, given to the model as an example.
 */
final readonly class DescriptionExample
{
    /**
     * @param int                                                        $number     rank of the example, from 1: it names the example and its image
     * @param float                                                      $similarity cosine similarity of the image with the one described
     * @param array<string, list<string|int|float|bool|AttributeEntity>> $values     the values by target key, in the format the model answers
     */
    public function __construct(
        public int $number,
        public string $assetId,
        public float $similarity,
        public array $values,
    ) {
    }

    /**
     * The IDs of the terms the example gives for a target.
     *
     * @return string[]
     */
    public function getEntityIds(string $key): array
    {
        $ids = [];
        foreach ($this->values[$key] ?? [] as $value) {
            if ($value instanceof AttributeEntity) {
                $ids[] = $value->getId();
            }
        }

        return $ids;
    }
}
