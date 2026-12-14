<?php

declare(strict_types=1);

namespace App\Service\Import\Profile;

/**
 * Turns a raw entry of a supplier into an entry of the native format (see ImportEntryNormalizer)
 * by the import profile of its integration, in this order:
 *
 * 1. the mapping rules, which read a field of the supplier (dotted path for nested JSON) and
 *    write a field of the entry; the fields that no rule reads are kept as they are, so that an
 *    entry of the native format needs no mapping;
 * 2. the key template, whose "{field}" placeholders read the raw fields, then the mapped ones;
 * 3. the collection path template (remote inbox);
 * 4. the default attribute values, for the attributes (and locales) the entry gives no value to.
 */
final class ImportEntryMapper
{
    private const string PLACEHOLDER_PATTERN = '/\{([^{}]+)}/';

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public function map(array $raw, ImportProfile $profile): array
    {
        $entry = $raw;

        $mapped = [];
        foreach ($profile->mapping as $rule) {
            $field = $rule['field'];
            if (array_key_exists($field, $raw)) {
                $value = $raw[$field];
                if ($field !== $rule['target'] && !isset($mapped[$field])) {
                    unset($entry[$field]);
                }
            } else {
                $value = self::getPath($raw, $field);
            }

            if (null === $value || '' === $value) {
                continue;
            }
            if (null !== $rule['split'] && is_string($value)) {
                $value = array_values(array_filter(
                    array_map(trim(...), explode($rule['split'], $value)),
                    static fn (string $v): bool => '' !== $v,
                ));
                if ([] === $value) {
                    continue;
                }
            }

            $target = $rule['target'];
            $mapped[$target] = true;
            if (str_starts_with($target, ImportProfileConfiguration::ATTRIBUTE_TARGET_PREFIX)) {
                $name = substr($target, strlen(ImportProfileConfiguration::ATTRIBUTE_TARGET_PREFIX));
                if (null !== $rule['locale']) {
                    $name .= ':'.$rule['locale'];
                }
                $entry['attributes'] = self::addAttributeValue(is_array($entry['attributes'] ?? null) ? $entry['attributes'] : [], $name, $value);
            } else {
                $entry[$target] = $value;
            }
        }

        if (null !== $profile->keyTemplate) {
            $key = trim(self::render($profile->keyTemplate, $raw, $entry));
            if ('' !== $key) {
                $entry['key'] = $key;
            }
        }

        if (null !== $profile->collectionPath && !$profile->maps('path') && !$profile->maps('collection')) {
            unset($entry['path']);
            if ('' !== $profile->collectionPath && !isset($entry['collection'])) {
                $path = trim(self::render($profile->collectionPath, $raw, $entry), " \t/");
                if ('' !== $path) {
                    $entry['path'] = $path;
                }
            }
        }

        if (!empty($profile->defaultAttributes)) {
            $given = [];
            foreach (is_array($entry['attributes'] ?? null) ? $entry['attributes'] : [] as $name => $value) {
                if (null !== $value && '' !== $value && [] !== $value) {
                    $given[(string) $name] = true;
                }
            }

            $attributes = is_array($entry['attributes'] ?? null) ? $entry['attributes'] : [];
            foreach ($profile->defaultAttributes as $default) {
                $name = $default['attribute'].(null !== $default['locale'] ? ':'.$default['locale'] : '');
                if (isset($given[$name])) {
                    continue;
                }
                $attributes = self::addAttributeValue($attributes, $name, $default['value']);
            }
            $entry['attributes'] = $attributes;
        }

        return $entry;
    }

    /**
     * Replaces the "{field}" placeholders by the values of the fields (a list is joined with
     * commas), a missing field by nothing.
     *
     * @param array<string, mixed> ...$sources looked up in this order
     */
    public static function render(string $template, array ...$sources): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER_PATTERN, static function (array $match) use ($sources): string {
            $field = trim($match[1]);
            foreach ($sources as $source) {
                $value = array_key_exists($field, $source) ? $source[$field] : self::getPath($source, $field);
                if (null !== $value) {
                    return self::flatten($value);
                }
            }

            return '';
        }, $template);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function getPath(array $data, string $path): mixed
    {
        if (!str_contains($path, '.')) {
            return $data[$path] ?? null;
        }

        $value = $data;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    private static function flatten(mixed $value): string
    {
        if (is_array($value)) {
            return implode(',', array_map(self::flatten(...), $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * A second value of an attribute turns it into a list; an empty value is replaced.
     *
     * @param array<array-key, mixed> $attributes
     *
     * @return array<array-key, mixed>
     */
    private static function addAttributeValue(array $attributes, string $name, mixed $value): array
    {
        if (!array_key_exists($name, $attributes) || in_array($attributes[$name], [null, '', []], true)) {
            $attributes[$name] = $value;

            return $attributes;
        }

        $current = is_array($attributes[$name]) ? $attributes[$name] : [$attributes[$name]];
        $attributes[$name] = array_values(array_merge($current, is_array($value) ? $value : [$value]));

        return $attributes;
    }
}
