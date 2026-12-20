<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Repository\Core\AttributeEntityRepository;

/**
 * Picks, in an entity list too large to be offered to the model, the terms the closest to the free
 * terms it gave.
 */
class EntityShortlister
{
    /**
     * A larger list is not read: its attribute is not described.
     */
    final public const int MAX_TERMS = 50_000;

    /**
     * Terms offered to the model.
     */
    final public const int MAX_SHORTLIST = 200;

    private const int SCORE_EQUAL = 100;
    private const int SCORE_COMMON_WORDS = 80;
    private const int SCORE_SPELLING = 70;

    /**
     * A shorter word (articles, prepositions…) does not bring two terms closer.
     */
    private const int MIN_WORD_LENGTH = 3;

    private readonly \Transliterator $transliterator;

    public function __construct(
        private readonly AttributeEntityRepository $attributeEntityRepository,
    ) {
        $this->transliterator = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()')
            ?? throw new \LogicException('Cannot create the transliterator');
    }

    /**
     * @param string[] $candidates
     *
     * @return string[] the IDs of the closest approved terms the attribute accepts, the best ones first
     */
    public function shortlist(EntityList $list, AttributeDefinition $definition, array $candidates): array
    {
        if ([] === $candidates) {
            return [];
        }

        // Arrays: thousands of entities would fill the memory
        $rows = $this->attributeEntityRepository
            ->createValuesQueryBuilder($list->getId(), AttributeEntity::STATUS_APPROVED, $definition)
            ->select('e.id, e.value, e.translations, e.synonyms')
            ->addOrderBy('e.position', 'ASC')
            ->addOrderBy('e.value', 'ASC')
            ->setMaxResults(self::MAX_TERMS)
            ->getQuery()
            ->getArrayResult();

        return $this->rank($rows, $candidates);
    }

    /**
     * @param iterable<array{id: string, value: ?string, translations: ?array<string, string>, synonyms: ?array<string, list<string>>}> $rows
     * @param string[]                                                                                                                  $candidates
     *
     * @return string[]
     */
    public function rank(iterable $rows, array $candidates): array
    {
        /** @var array<string, int> $candidateLengths characters of the words, by normalized candidate */
        $candidateLengths = [];
        /** @var array<string, list<string>> $candidatesByWord */
        $candidatesByWord = [];
        foreach ($candidates as $candidate) {
            $candidate = $this->normalize($candidate);
            if ('' === $candidate || isset($candidateLengths[$candidate])) {
                continue;
            }
            $words = self::getWords($candidate);
            $candidateLengths[$candidate] = self::getLength($words);
            foreach ($words as $word) {
                $candidatesByWord[$word][] = $candidate;
            }
        }
        if ([] === $candidateLengths) {
            return [];
        }

        $scores = [];
        foreach ($rows as $row) {
            $score = 0.0;
            $names = [(string) $row['value'], ...array_values($row['translations'] ?? []), ...array_merge(...array_values($row['synonyms'] ?? []))];
            foreach (array_unique($names) as $name) {
                $score = max($score, $this->score($this->normalize($name), $candidateLengths, $candidatesByWord));
            }
            if ($score > 0) {
                $scores[(string) $row['id']] = $score;
            }
        }
        arsort($scores);

        return array_map(strval(...), array_keys(array_slice($scores, 0, self::MAX_SHORTLIST, true)));
    }

    /**
     * @param array<string, int>          $candidateLengths
     * @param array<string, list<string>> $candidatesByWord
     */
    private function score(string $name, array $candidateLengths, array $candidatesByWord): float
    {
        if ('' === $name) {
            return 0;
        }
        if (isset($candidateLengths[$name])) {
            return self::SCORE_EQUAL;
        }

        $score = 0.0;

        $words = self::getWords($name);
        $common = [];
        foreach ($words as $word) {
            foreach ($candidatesByWord[$word] ?? [] as $candidate) {
                $common[$candidate] = ($common[$candidate] ?? 0) + strlen($word);
            }
        }
        if ([] !== $common) {
            $length = self::getLength($words);
            foreach ($common as $candidate => $commonLength) {
                $score = max($score, self::SCORE_COMMON_WORDS * 2 * $commonLength / ($length + $candidateLengths[$candidate]));
            }
        }

        $nameLength = strlen($name);
        foreach (array_keys($candidateLengths) as $candidate) {
            // A numeric candidate is an integer key
            $candidate = (string) $candidate;
            $maxLength = max($nameLength, strlen($candidate));
            $maxDistance = intdiv($maxLength, 4);
            if (abs($nameLength - strlen($candidate)) > $maxDistance) {
                continue;
            }
            $distance = levenshtein($name, $candidate);
            if ($distance <= $maxDistance) {
                $score = max($score, self::SCORE_SPELLING * (1 - $distance / $maxLength));
            }
        }

        return $score;
    }

    /**
     * Without case, accents nor punctuation.
     */
    private function normalize(string $term): string
    {
        $ascii = $this->transliterator->transliterate($term);
        $term = false !== $ascii ? $ascii : mb_strtolower($term);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $term));
    }

    /**
     * The distinct words of a normalized term, without the mark of the plural.
     *
     * @return list<string>
     */
    private static function getWords(string $term): array
    {
        $words = [];
        foreach (explode(' ', $term) as $word) {
            if (strlen($word) >= self::MIN_WORD_LENGTH) {
                $words[strlen($word) > self::MIN_WORD_LENGTH && in_array($word[-1], ['s', 'x'], true) ? substr($word, 0, -1) : $word] = true;
            }
        }

        return array_map(strval(...), array_keys($words));
    }

    /**
     * @param list<string> $words
     */
    private static function getLength(array $words): int
    {
        return array_sum(array_map(strlen(...), $words));
    }
}
