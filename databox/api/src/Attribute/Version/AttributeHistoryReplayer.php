<?php

declare(strict_types=1);

namespace App\Attribute\Version;

/**
 * Rebuilds the past state of an attribute (asset, definition, locale) from its current state,
 * by undoing its versions from the most recent to the oldest one.
 *
 * A version is an array with the keys of AttributeVersion: id, sequence, removed, added,
 * patch, baseHash, resultHash.
 */
final readonly class AttributeHistoryReplayer
{
    public function __construct(
        private AttributeTextPatcher $textPatcher,
    ) {
    }

    /**
     * @param list<array<string, mixed>>     $state    the current items of the attribute
     * @param iterable<array<string, mixed>> $versions the versions to undo, in any order
     */
    public function rewind(array $state, iterable $versions): RewindResult
    {
        $versions = [...$versions];
        usort($versions, static fn (array $a, array $b): int => [(int) $b['sequence'], (string) $b['id']] <=> [(int) $a['sequence'], (string) $a['id']]);

        $clean = true;
        foreach ($versions as $version) {
            if (null !== ($version['patch'] ?? null)) {
                $state = $this->unpatch($state, $version);
                if (null === $state) {
                    return new RewindResult([], false, true);
                }
                continue;
            }

            foreach ($version['added'] ?? [] as $value) {
                $index = self::find($state, (string) $value);
                if (null === $index) {
                    $clean = false;
                    continue;
                }
                array_splice($state, $index, 1);
            }

            foreach ($version['removed'] ?? [] as $item) {
                if (null !== self::find($state, (string) $item['value'])) {
                    $clean = false;
                    continue;
                }
                $state[] = $item;
            }
        }

        return new RewindResult(self::sort($state), $clean, false);
    }

    /**
     * @param list<array<string, mixed>> $state
     * @param array<string, mixed>       $version
     *
     * @return list<array<string, mixed>>|null null when the text of the version is not found or not restored exactly
     */
    private function unpatch(array $state, array $version): ?array
    {
        foreach ($state as $index => $item) {
            $value = (string) $item['value'];
            if (AttributeTextPatcher::hash($value) !== $version['baseHash']) {
                continue;
            }

            $old = $this->textPatcher->apply((string) $version['patch'], $value);
            if (null === $old || AttributeTextPatcher::hash($old) !== $version['resultHash']) {
                return null;
            }

            $state[$index] = [
                ...($version['removed'][0] ?? $item),
                'value' => $old,
            ];
            unset($state[$index]['id']);

            return $state;
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $state
     */
    private static function find(array $state, string $value): ?int
    {
        foreach ($state as $index => $item) {
            if ((string) $item['value'] === $value) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $state
     *
     * @return list<array<string, mixed>>
     */
    public static function sort(array $state): array
    {
        usort($state, static fn (array $a, array $b): int => [(int) ($a['position'] ?? 0), (string) $a['value']] <=> [(int) ($b['position'] ?? 0), (string) $b['value']]);

        return $state;
    }
}
