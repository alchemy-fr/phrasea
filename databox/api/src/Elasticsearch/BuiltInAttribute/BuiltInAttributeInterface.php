<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Api\Filter\Group\GroupValue;
use App\Entity\Core\Asset;
use Elastica\Query;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AutoconfigureTag(self::TAG)]
interface BuiltInAttributeInterface
{
    final public const string TAG = 'app.built_in_attribute';

    /**
     * De-normalize value from database to PHP.
     */
    public function denormalizeValue(?string $value): mixed;

    /**
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>|null>
     */
    public function normalizeBuckets(array $buckets): array;

    public function resolveGroupValue(string $name, mixed $value): GroupValue;

    public static function getName(): string;

    public static function getKey(): string;

    public function isSortable(): bool;

    public function isSearchable(): bool;

    public function isFacet(): bool;

    public function getValueFromAsset(Asset $asset): mixed;

    public function buildFacet(Query $query, TranslatorInterface $translator): void;

    public function getType(): string;

    public function isMultiple(): bool;

    public function includesMissing(): bool;

    /**
     * @param array<string, mixed> $options the search options (see AQLToESQuery::OPT_TRUSTED_CONDITIONS)
     */
    public function normalizeValueForSearch(mixed $value, array $options = []): mixed;

    /**
     * Normalizes the values of a list in a condition at once, with the same rules as
     * normalizeValueForSearch() applied to each value.
     *
     * @param array<mixed>         $values  the values, keys preserved in their order
     * @param array<string, mixed> $options the search options (see AQLToESQuery::OPT_TRUSTED_CONDITIONS)
     *
     * @return array<mixed>
     */
    public function normalizeValuesForSearch(array $values, array $options = []): array;

    public function isEnabled(): bool;
}
