<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Attribute\AttributeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The highlight part of an asset search request, tuned by the SEARCH_HIGHLIGHT_* variables.
 *
 * Highlighting costs far more than the search itself on a large index, for two reasons:
 * - an `attrs.*` wildcard makes Elasticsearch go through every mapped attribute field (up to the
 *   total fields limit of the index) for each hit, so by default only the attribute fields the
 *   query searches are highlighted: the others return no highlight anyway;
 * - a fuzzy query is matched by an automaton Elasticsearch builds again for each hit and each
 *   highlighted field (seconds for a page of hits with two edits, ten times less with one), so by
 *   default the highlight query is the search query without fuzziness: the words only found by
 *   approximation are not highlighted.
 *
 * The highlight query is made of the criteria of the user only: the filters the search adds (access
 * control, attribute filter rules, status…) would otherwise be matched again against each highlighted
 * field of each hit, for nothing (about half of the time of a highlight).
 */
final readonly class AssetHighlight
{
    /**
     * The highlight query has no fuzziness.
     */
    public const string FUZZINESS_NONE = 'none';

    /**
     * The highlight query keeps the fuzziness of the search query.
     */
    public const string FUZZINESS_QUERY = 'query';

    /**
     * Queries keyed by the field they search: {"match": {"<field>": …}}.
     */
    private const array FIELD_KEYED_QUERIES = [
        'match',
        'match_phrase',
        'match_phrase_prefix',
        'match_bool_prefix',
        'term',
        'terms',
        'prefix',
        'wildcard',
        'fuzzy',
        'regexp',
        'intervals',
    ];

    /**
     * Queries listing the fields they search: {"multi_match": {"fields": ["<field>^<boost>", …]}}.
     */
    private const array FIELD_LISTING_QUERIES = [
        'multi_match',
        'query_string',
        'simple_query_string',
    ];

    /**
     * @param string $fuzziness         self::FUZZINESS_NONE, self::FUZZINESS_QUERY or an Elasticsearch
     *                                  fuzziness applied to the fuzzy clauses ("1", "AUTO:5,100"…)
     * @param int    $prefixLength      the leading characters a fuzzy match must share, 0 for the
     *                                  ones of the search query
     * @param int    $maxAnalyzedOffset the characters of each value analyzed, 0 for the index setting
     */
    public function __construct(
        #[Autowire(env: 'bool:SEARCH_HIGHLIGHT_ENABLED')]
        private bool $enabled = true,
        #[Autowire(env: 'bool:SEARCH_HIGHLIGHT_ALL_ATTRIBUTES')]
        private bool $allAttributes = false,
        #[Autowire(env: 'SEARCH_HIGHLIGHT_FUZZINESS')]
        private string $fuzziness = self::FUZZINESS_NONE,
        #[Autowire(env: 'int:SEARCH_HIGHLIGHT_PREFIX_LENGTH')]
        private int $prefixLength = 0,
        #[Autowire(env: 'int:SEARCH_HIGHLIGHT_MAX_ANALYZED_OFFSET')]
        private int $maxAnalyzedOffset = 0,
    ) {
        if (!\in_array($this->fuzziness, [self::FUZZINESS_NONE, self::FUZZINESS_QUERY], true)
            && 1 !== preg_match('#^(0|1|2|AUTO(:\d+,\d+)?)$#', $this->fuzziness)) {
            throw new \InvalidArgumentException(sprintf('Invalid SEARCH_HIGHLIGHT_FUZZINESS "%s": expected "%s", "%s", 0, 1, 2, AUTO or AUTO:<low>,<high>', $this->fuzziness, self::FUZZINESS_NONE, self::FUZZINESS_QUERY));
        }
        if ($this->prefixLength < 0 || $this->maxAnalyzedOffset < 0) {
            throw new \InvalidArgumentException('SEARCH_HIGHLIGHT_PREFIX_LENGTH and SEARCH_HIGHLIGHT_MAX_ANALYZED_OFFSET cannot be negative');
        }
    }

    /**
     * @param array<string, mixed>|null $query the criteria of the user (query string, conditions), as an
     *                                         Elasticsearch query, null when the search has none
     *
     * @return array<string, mixed>|null null when the highlight is disabled or there is nothing to highlight
     */
    public function create(?array $query): ?array
    {
        if (!$this->enabled || null === $query) {
            return null;
        }

        $fields = [
            'name' => [
                'fragment_size' => 255,
                'number_of_fragments' => 1,
            ],
        ];
        $attributeFields = $this->allAttributes
            ? [AttributeInterface::ATTRIBUTES_FIELD.'.*']
            : self::collectAttributeFields($query);
        foreach ($attributeFields as $field) {
            $fields[$field] = [
                'number_of_fragments' => 20,
            ];
        }

        $highlight = [
            'pre_tags' => ['[hl]'],
            'post_tags' => ['[/hl]'],
            'fields' => $fields,
        ];

        if ($this->maxAnalyzedOffset > 0) {
            $highlight['max_analyzed_offset'] = $this->maxAnalyzedOffset;
        }

        $highlight['highlight_query'] = self::FUZZINESS_QUERY !== $this->fuzziness || $this->prefixLength > 0
            ? $this->tuneFuzziness($query)
            : $query;

        return $highlight;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string[] the attribute fields, locale wildcards kept (e.g. "attrs.*.title_text_s")
     */
    private static function collectAttributeFields(array $query): array
    {
        $fields = [];
        self::walk($query, $fields);

        return array_keys($fields);
    }

    /**
     * @param array<mixed>        $node
     * @param array<string, true> $fields
     */
    private static function walk(array $node, array &$fields): void
    {
        foreach ($node as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }

            if (\in_array($key, self::FIELD_KEYED_QUERIES, true)) {
                foreach (array_keys($value) as $field) {
                    self::add((string) $field, $fields);
                }
            } elseif (\in_array($key, self::FIELD_LISTING_QUERIES, true)) {
                foreach ($value['fields'] ?? [] as $field) {
                    if (\is_string($field)) {
                        self::add(explode('^', $field, 2)[0], $fields);
                    }
                }
            }

            self::walk($value, $fields);
        }
    }

    /**
     * @param array<string, true> $fields
     */
    private static function add(string $field, array &$fields): void
    {
        if (str_starts_with($field, AttributeInterface::ATTRIBUTES_FIELD.'.')) {
            $fields[$field] = true;
        }
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function tuneFuzziness(array $node): array
    {
        if (\array_key_exists('fuzziness', $node)) {
            if (self::FUZZINESS_NONE === $this->fuzziness) {
                unset($node['fuzziness'], $node['prefix_length']);
            } else {
                if (self::FUZZINESS_QUERY !== $this->fuzziness) {
                    $node['fuzziness'] = $this->fuzziness;
                }
                if ($this->prefixLength > 0) {
                    $node['prefix_length'] = $this->prefixLength;
                }
            }
        }

        foreach ($node as $key => $value) {
            if (\is_array($value)) {
                $node[$key] = $this->tuneFuzziness($value);
            }
        }

        return $node;
    }
}
