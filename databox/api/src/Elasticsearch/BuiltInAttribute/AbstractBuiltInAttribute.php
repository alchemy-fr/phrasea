<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Api\Filter\Group\GroupValue;
use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Elasticsearch\ESFacetInterface;
use Doctrine\Common\Collections\Collection;
use Elastica\Aggregation;
use Elastica\Query;
use Symfony\Contracts\Translation\TranslatorInterface;

abstract class AbstractBuiltInAttribute implements BuiltInAttributeInterface
{
    public function getType(): string
    {
        return TextAttributeType::NAME;
    }

    public function resolveGroupValue(string $name, mixed $value): GroupValue
    {
        if ($value instanceof Collection) {
            $keys = [];
            $values = [];

            foreach ($value as $item) {
                $item = $this->resolveCollectionItem($item);
                $keys[] = $this->resolveKey($item);
                $values[] = $this->resolveItem($item) ?? $this->resolveLabel($item);
            }

            sort($keys);

            return new GroupValue($name, $this->getType(), implode(',', $keys), $values);
        }

        $item = $this->resolveCollectionItem($value);

        return new GroupValue($name, $this->getType(), $this->resolveKey($item), [$this->resolveItem($item) ?? $this->resolveLabel($item)]);
    }

    public function denormalizeValue(?string $value): mixed
    {
        return $value;
    }

    /**
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>|null>
     */
    public function normalizeBuckets(array $buckets): array
    {
        return $buckets;
    }

    protected function resolveCollectionItem(mixed $item): mixed
    {
        return $item;
    }

    /**
     * Returns the object containing necessary properties for client display.
     *
     * @return object|array<string, mixed>|null
     */
    protected function resolveItem(mixed $value)
    {
        return null;
    }

    protected function resolveLabel(mixed $value): string
    {
        if (BooleanAttributeType::NAME === $this->getType()) {
            return $value ? 'True' : 'False';
        }

        return $value ?? '';
    }

    protected function resolveKey(mixed $value): string
    {
        if (BooleanAttributeType::NAME === $this->getType()) {
            return $value ? 'true' : 'false';
        }

        return $value ?? '';
    }

    public function isSortable(): bool
    {
        return true;
    }

    public function isSearchable(): bool
    {
        return true;
    }

    public function isFacet(): bool
    {
        return true;
    }

    public function buildFacet(Query $query, TranslatorInterface $translator): void
    {
        $agg = new Aggregation\Terms(static::getKey());
        $agg->setField(static::getName());
        $agg->setSize($this->getAggregationSize());
        $agg->setMeta($this->getAggregationMeta($translator));
        $query->addAggregation($agg);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getAggregationMeta(TranslatorInterface $translator): array
    {
        $translationKey = $this->getAggregationTranslationKey();
        $meta = [
            'displayName' => $translator->trans(sprintf('facet.%s.name', $translationKey)),
            'sortable' => $this->isSortable(),
        ];
        if (TextAttributeType::NAME !== $this->getType()) {
            $meta['type'] = $this->getType();
        }
        if (ESFacetInterface::TYPE_TEXT !== $this->getFacetWidget()) {
            $meta['widget'] = $this->getFacetWidget();
        }

        return $meta;
    }

    public function isMultiple(): bool
    {
        return false;
    }

    protected function getAggregationSize(): int
    {
        return 20;
    }

    protected function getFacetWidget(): string
    {
        return ESFacetInterface::TYPE_TEXT;
    }

    public function includesMissing(): bool
    {
        return true;
    }

    abstract protected function getAggregationTranslationKey(): string;

    /**
     * @param array<string, mixed> $options
     */
    public function normalizeValueForSearch(mixed $value, array $options = []): mixed
    {
        return $value;
    }

    /**
     * @param array<mixed>         $values
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    public function normalizeValuesForSearch(array $values, array $options = []): array
    {
        return array_map(fn (mixed $value): mixed => $this->normalizeValueForSearch($value, $options), $values);
    }

    public function isEnabled(): bool
    {
        return true;
    }
}
