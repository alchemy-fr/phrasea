<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

abstract class AbstractLabelledBuiltInAttribute extends AbstractBuiltInAttribute
{
    #[\Override]
    /**
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>>
     */
    public function normalizeBuckets(array $buckets): array
    {
        return array_map(function (array $bucket): array {
            $newKey = [
                'value' => $bucket['key'],
                'label' => $this->resolveLabel($bucket['key']),
            ];

            $item = $this->resolveItem($bucket['key']);
            if (null !== $item) {
                $newKey['item'] = $item;
            }

            $bucket['key'] = $newKey;

            return $bucket;
        }, $buckets);
    }
}
