<?php

declare(strict_types=1);

namespace App\Tests\Unit\ElasticSearch;

use App\Elasticsearch\AssetHighlight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AssetHighlightTest extends TestCase
{
    private const array EXACT = [
        'query' => 'anne-christine',
        'fields' => ['attrs._.author_text_s^1', 'attrs.*.title_text_s^1', 'attrs._.date_date_s.text^1', 'name^1'],
        'boost' => 5,
    ];

    private const array FUZZY = [
        'query' => 'anne-christine',
        'fuzziness' => 'AUTO:5,8',
        'fields' => ['attrs._.author_text_s^1', 'attrs.*.tags_entity_m.synonyms^0.5'],
    ];

    /**
     * @param array<string, mixed> $fuzzy
     *
     * @return array<string, mixed>
     */
    private static function query(array $fuzzy = self::FUZZY): array
    {
        return [
            'bool' => [
                'filter' => [
                    ['bool' => ['must' => [['term' => ['deleted' => false]]]]],
                    ['terms' => ['attrs._.client_keyword_s' => ['ACME'], 'boost' => 1]],
                ],
                'must' => [
                    ['bool' => ['should' => [['multi_match' => self::EXACT], ['multi_match' => $fuzzy]]]],
                    ['match_phrase' => ['attrs.fr.description_text_s' => ['query' => 'lac']]],
                    ['wildcard' => ['attrs._.code_keyword_s.raw' => ['value' => 'AB*']]],
                    ['range' => ['attrs._.year_number_s' => ['gte' => 2000]]],
                    ['exists' => ['field' => 'attrs._.lieu_text_s']],
                ],
            ],
        ];
    }

    public function testTheQueriedAttributeFieldsAreHighlightedWithoutFuzzinessByDefault(): void
    {
        $highlight = new AssetHighlight()->create(self::query());

        $this->assertSame(['[hl]'], $highlight['pre_tags']);
        $this->assertSame(['[/hl]'], $highlight['post_tags']);
        $this->assertSame([
            'name',
            'attrs._.client_keyword_s',
            'attrs._.author_text_s',
            'attrs.*.title_text_s',
            'attrs._.date_date_s.text',
            'attrs.*.tags_entity_m.synonyms',
            'attrs.fr.description_text_s',
            'attrs._.code_keyword_s.raw',
        ], array_keys($highlight['fields']));
        $this->assertSame(['fragment_size' => 255, 'number_of_fragments' => 1], $highlight['fields']['name']);
        $this->assertSame(['number_of_fragments' => 20], $highlight['fields']['attrs.*.title_text_s']);

        $fuzzy = self::FUZZY;
        unset($fuzzy['fuzziness']);
        $this->assertSame(self::query($fuzzy), $highlight['highlight_query']);
        $this->assertArrayNotHasKey('max_analyzed_offset', $highlight);
    }

    public function testAQueryWithoutFuzzinessIsHighlightedAsIs(): void
    {
        $highlight = new AssetHighlight()->create([
            'bool' => ['filter' => [['term' => ['workspaceId' => 'w1']], ['match' => ['name' => 'x']]]],
        ]);

        $this->assertSame(['name'], array_keys($highlight['fields']));
        $this->assertArrayNotHasKey('highlight_query', $highlight);
    }

    public function testTheHighlightCanBeDisabled(): void
    {
        $this->assertNull(new AssetHighlight(enabled: false)->create(self::query()));
    }

    public function testEveryAttributeFieldCanBeHighlighted(): void
    {
        $highlight = new AssetHighlight(allAttributes: true)->create(self::query());

        $this->assertSame(['name', 'attrs.*'], array_keys($highlight['fields']));
    }

    /**
     * @param array<string, mixed>|null $expected the fuzzy clause of the highlight query, null without highlight query
     */
    #[DataProvider('provideFuzziness')]
    public function testTheFuzzinessOfTheHighlightIsTuned(string $fuzziness, int $prefixLength, ?array $expected): void
    {
        $highlight = new AssetHighlight(fuzziness: $fuzziness, prefixLength: $prefixLength)->create(self::query());

        if (null === $expected) {
            $this->assertArrayNotHasKey('highlight_query', $highlight);
        } else {
            $this->assertSame(self::query($expected), $highlight['highlight_query']);
        }
    }

    /**
     * @return iterable<string, array{string, int, array<string, mixed>|null}>
     */
    public static function provideFuzziness(): iterable
    {
        yield 'as the search' => [AssetHighlight::FUZZINESS_QUERY, 0, null];
        yield 'as the search, with a prefix' => [AssetHighlight::FUZZINESS_QUERY, 1, [...self::FUZZY, 'prefix_length' => 1]];
        yield 'one typo' => ['AUTO:5,100', 0, [...self::FUZZY, 'fuzziness' => 'AUTO:5,100']];
        yield 'one typo, with a prefix' => ['1', 2, [...self::FUZZY, 'fuzziness' => '1', 'prefix_length' => 2]];
    }

    public function testTheAnalyzedLengthCanBeLimited(): void
    {
        $highlight = new AssetHighlight(maxAnalyzedOffset: 1000)->create(self::query());

        $this->assertSame(1000, $highlight['max_analyzed_offset']);
    }

    #[DataProvider('provideInvalidFuzziness')]
    public function testAnInvalidFuzzinessIsRefused(string $fuzziness): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AssetHighlight(fuzziness: $fuzziness);
    }

    /**
     * @return iterable<int, array{string}>
     */
    public static function provideInvalidFuzziness(): iterable
    {
        yield ['3'];
        yield ['auto'];
        yield ['AUTO:5'];
        yield [''];
    }
}
