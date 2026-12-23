<?php

declare(strict_types=1);

namespace App\Attribute\Type;

use App\Elasticsearch\ESFacetInterface;
use App\Elasticsearch\SearchType;

abstract class AbstractAttributeType implements AttributeTypeInterface
{
    public function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof \Stringable) {
            $value = $value->__toString();
        }

        if (is_string($value)) {
            $value = trim($value);
            if ('' === $value) {
                return null;
            }
        }

        return $value;
    }

    public function convertToDbValue(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (\is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        return null;
    }

    public function denormalizeValue(?string $value): mixed
    {
        return $value;
    }

    public function getStringValue(?string $value, ?string $locale): string
    {
        return (string) $this->denormalizeValue($value);
    }

    public function normalizeElasticsearchValue(?string $value): mixed
    {
        return $value;
    }

    public function getFacetType(): string
    {
        return ESFacetInterface::TYPE_TEXT;
    }

    public function isMappingLocaleAware(): bool
    {
        return false;
    }

    public function isLocaleAware(): bool
    {
        return false;
    }

    public function supportsSuggest(): bool
    {
        return false;
    }

    public function supportsTranslations(): bool
    {
        return false;
    }

    public function getGroupValueLabel(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        return (string) $value;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getElasticSearchMapping(string $locale): ?array
    {
        return [];
    }

    /**
     * @return list<string>|null
     */
    public function validate(mixed $value): ?array
    {
        return null;
    }

    public function supportsAggregation(): bool
    {
        return false;
    }

    public function getAggregationField(): ?string
    {
        return null;
    }

    /**
     * @param list<array<string, mixed>> $buckets
     *
     * @return list<array<string, mixed>|null>
     */
    public function normalizeBuckets(array $buckets): array
    {
        return $buckets;
    }

    public function getElasticSearchTextSubField(): ?string
    {
        return null;
    }

    public function getElasticSearchSearchType(): ?SearchType
    {
        return null;
    }

    public function getAdditionalSubFields(int $boost): array
    {
        return [];
    }

    public function supportsElasticSearchFuzziness(): bool
    {
        return false;
    }

    public function isListed(): bool
    {
        return true;
    }

    public function supportsLengthLimits(): bool
    {
        return false;
    }

    public function supportsValueLimits(): bool
    {
        return false;
    }

    public function getElasticSearchRawField(): ?string
    {
        return null;
    }

    public function getElasticSearchSortSubField(): ?string
    {
        return null;
    }
}
