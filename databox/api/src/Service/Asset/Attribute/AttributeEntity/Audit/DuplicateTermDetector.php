<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute\AttributeEntity\Audit;

/**
 * Finds the probable duplicates among the terms of a list, without comparing every pair of terms:
 *
 * - "same_form": the same normalized form (case, accents, punctuation, word order, simple plural);
 * - "one_letter": one letter apart (insertion, deletion or substitution), from 5 characters, found
 *   through an index of the forms with one character deleted (two forms one letter apart share one);
 * - "synonym": a synonym or a translation of a term is the label or a translation of another one.
 *
 * Homonyms are told apart by their parent or their note: terms of different parents, or with
 * different notes, are never duplicates. Nor are terms whose numbers differ ("Lot 1", "Lot 2").
 */
final class DuplicateTermDetector
{
    final public const string REASON_SAME_FORM = 'same_form';
    final public const string REASON_ONE_LETTER = 'one_letter';
    final public const string REASON_SYNONYM = 'synonym';

    /**
     * Forms shorter than this are only compared as a whole: one letter makes another word of them.
     */
    final public const int ONE_LETTER_MIN_LENGTH = 5;

    /**
     * @var array<string, string>
     */
    private array $parents = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $reasons = [];

    /**
     * @param iterable<array{id: string, value: ?string, translations?: ?array<string, string>, synonyms?: ?array<string, list<string>>, note?: ?string, parentId?: ?string}> $terms
     *
     * @return list<array{ids: list<string>, reasons: list<string>}> the groups of probable duplicates, in the order of the terms
     */
    public function detect(iterable $terms): array
    {
        $this->parents = [];
        $this->reasons = [];

        $order = [];
        /** @var array<string, array<string, list<string>>> $byForm term IDs by form, then by signature */
        $byForm = [];
        /** @var array<string, array<string, list<string>>> $byName term IDs by form of their label or translations, then by signature */
        $byName = [];
        /** @var array<string, array{signature: string, aliases: list<string>}> $aliases */
        $aliases = [];

        foreach ($terms as $term) {
            $id = $term['id'];
            $order[$id] = count($order);
            $this->parents[$id] = $id;
            $signature = ($term['parentId'] ?? '').'|'.self::normalize((string) ($term['note'] ?? ''));

            $form = self::normalize((string) ($term['value'] ?? ''));
            if ('' !== $form) {
                $byForm[$form][$signature][] = $id;
                $byName[$form][$signature][] = $id;
            }

            $termAliases = [];
            foreach ($term['translations'] ?? [] as $translation) {
                $translationForm = self::normalize((string) $translation);
                if ('' !== $translationForm && $translationForm !== $form) {
                    $byName[$translationForm][$signature][] = $id;
                    $termAliases[] = $translationForm;
                }
            }
            foreach ($term['synonyms'] ?? [] as $synonyms) {
                foreach ((array) $synonyms as $synonym) {
                    $synonymForm = self::normalize((string) $synonym);
                    if ('' !== $synonymForm && $synonymForm !== $form) {
                        $termAliases[] = $synonymForm;
                    }
                }
            }
            if ([] !== $termAliases) {
                $aliases[$id] = ['signature' => $signature, 'aliases' => array_values(array_unique($termAliases))];
            }
        }

        foreach ($byForm as $bySignature) {
            foreach ($bySignature as $ids) {
                $this->unionAll($ids, self::REASON_SAME_FORM);
            }
        }

        $this->findOneLetterApart($byForm);

        foreach ($aliases as $id => $alias) {
            foreach ($alias['aliases'] as $aliasForm) {
                foreach ($byName[$aliasForm][$alias['signature']] ?? [] as $otherId) {
                    if ($otherId !== $id) {
                        $this->union($id, $otherId, self::REASON_SYNONYM);
                    }
                }
            }
        }

        $groups = [];
        foreach (array_keys($this->parents) as $id) {
            $groups[$this->find((string) $id)][] = (string) $id;
        }

        $result = [];
        foreach ($groups as $root => $ids) {
            if (count($ids) < 2) {
                continue;
            }
            usort($ids, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
            $reasons = array_keys($this->reasons[$root] ?? []);
            sort($reasons);
            $result[] = ['ids' => $ids, 'reasons' => $reasons];
        }
        usort($result, static fn (array $a, array $b): int => $order[$a['ids'][0]] <=> $order[$b['ids'][0]]);

        return $result;
    }

    /**
     * Lower case, without accents, punctuation nor word order, each word in the singular, the numbers without leading zeros.
     */
    public static function normalize(string $label): string
    {
        if (class_exists(\Normalizer::class)) {
            $label = \Normalizer::normalize($label, \Normalizer::FORM_KD) ?: $label;
        }
        $label = (string) preg_replace('/\p{Mn}+/u', '', $label);
        $label = mb_strtolower($label);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map(self::singular(...), $words);
        sort($words, SORT_STRING);

        return implode(' ', $words);
    }

    private static function singular(string $word): string
    {
        if (ctype_digit($word)) {
            return ltrim($word, '0') ?: '0';
        }
        if (mb_strlen($word) > 3 && preg_match('/[^s][sx]$/u', $word)) {
            return mb_substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * @param array<string, array<string, list<string>>> $byForm
     */
    private function findOneLetterApart(array $byForm): void
    {
        /** @var array<string, list<string>> $variants the forms by form with one character deleted (and by form) */
        $variants = [];
        foreach (array_keys($byForm) as $form) {
            $form = (string) $form;
            $length = mb_strlen($form);
            if ($length < self::ONE_LETTER_MIN_LENGTH) {
                continue;
            }
            $variants[$form][] = $form;
            $deletions = [];
            for ($i = 0; $i < $length; ++$i) {
                $deletions[mb_substr($form, 0, $i).mb_substr($form, $i + 1)] = true;
            }
            foreach (array_keys($deletions) as $deletion) {
                $variants[(string) $deletion][] = $form;
            }
        }

        $compared = [];
        foreach ($variants as $forms) {
            $count = count($forms);
            for ($i = 0; $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    [$a, $b] = $forms[$i] < $forms[$j] ? [$forms[$i], $forms[$j]] : [$forms[$j], $forms[$i]];
                    if ($a === $b || isset($compared[$a."\0".$b])) {
                        continue;
                    }
                    $compared[$a."\0".$b] = true;
                    if (mb_strlen($a) < self::ONE_LETTER_MIN_LENGTH || mb_strlen($b) < self::ONE_LETTER_MIN_LENGTH) {
                        continue;
                    }
                    if (self::numbers($a) !== self::numbers($b) || !self::isOneEditApart($a, $b)) {
                        continue;
                    }
                    foreach ($byForm[$a] as $signature => $ids) {
                        foreach ($byForm[$b][$signature] ?? [] as $otherId) {
                            $this->union($ids[0], $otherId, self::REASON_ONE_LETTER);
                        }
                    }
                }
            }
        }
    }

    private static function numbers(string $form): string
    {
        preg_match_all('/\d+/', $form, $matches);
        $numbers = array_map(static fn (string $n): string => ltrim($n, '0') ?: '0', $matches[0]);
        sort($numbers, SORT_STRING);

        return implode(',', $numbers);
    }

    /**
     * Whether one insertion, deletion or substitution turns one form into the other.
     */
    public static function isOneEditApart(string $a, string $b): bool
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $lengthA = count($a);
        $lengthB = count($b);
        if (abs($lengthA - $lengthB) > 1) {
            return false;
        }
        if ($lengthA > $lengthB) {
            [$a, $b, $lengthA, $lengthB] = [$b, $a, $lengthB, $lengthA];
        }

        $i = 0;
        while ($i < $lengthA && $a[$i] === $b[$i]) {
            ++$i;
        }
        if ($i === $lengthA) {
            // $a starts $b: equal, or one letter added at the end
            return $lengthB === $lengthA + 1;
        }
        if ($lengthA === $lengthB) {
            return array_slice($a, $i + 1) === array_slice($b, $i + 1);
        }

        return array_slice($a, $i) === array_slice($b, $i + 1);
    }

    /**
     * @param list<string> $ids
     */
    private function unionAll(array $ids, string $reason): void
    {
        for ($i = 1, $count = count($ids); $i < $count; ++$i) {
            $this->union($ids[0], $ids[$i], $reason);
        }
    }

    private function union(string $a, string $b, string $reason): void
    {
        $rootA = $this->find($a);
        $rootB = $this->find($b);
        if ($rootA !== $rootB) {
            $this->parents[$rootB] = $rootA;
            $this->reasons[$rootA] = ($this->reasons[$rootA] ?? []) + ($this->reasons[$rootB] ?? []);
            unset($this->reasons[$rootB]);
        }
        $this->reasons[$rootA][$reason] = true;
    }

    private function find(string $id): string
    {
        $root = $id;
        while ($this->parents[$root] !== $root) {
            $root = $this->parents[$root];
        }
        while ($this->parents[$id] !== $root) {
            $next = $this->parents[$id];
            $this->parents[$id] = $root;
            $id = $next;
        }

        return $root;
    }
}
