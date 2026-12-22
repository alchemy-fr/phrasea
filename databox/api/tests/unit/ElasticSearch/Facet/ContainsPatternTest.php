<?php

declare(strict_types=1);

namespace App\Tests\Unit\ElasticSearch\Facet;

use App\Elasticsearch\Facet\ContainsPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContainsPatternTest extends TestCase
{
    #[DataProvider('getMatchCases')]
    public function testMatches(string $search, string $value, bool $expected): void
    {
        $regexp = ContainsPattern::toRegexp($search);
        $this->assertNotNull($regexp);

        // The syntax used is common to Lucene, whose expressions are anchored, and PCRE
        $this->assertSame($expected, 1 === preg_match('/^(?:'.$regexp.')$/us', $value), $regexp);
        $this->assertSame($expected, ContainsPattern::matches($value, $search));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function getMatchCases(): iterable
    {
        yield 'anywhere' => ['ari', 'In Paris', true];
        yield 'absent' => ['rome', 'In Paris', false];
        yield 'lowercase' => ['paris', 'PARIS', true];
        yield 'uppercase' => ['PARIS', 'paris', true];
        yield 'accents of the value' => ['ete', 'L’Été dernier', true];
        yield 'accents of the text' => ['ÉTÉ', 'ete', true];
        yield 'decomposed accents of the text' => ["e\u{301}te\u{301}", 'Été', true];
        yield 'ligature of the value' => ['coeur', 'Cœur', true];
        yield 'ligature of the text' => ['CŒUR', 'coeur', true];
        yield 'eszett' => ['strasse', 'Straße', true];
        yield 'other alphabet' => ['москва', 'Москва', true];
        yield 'letter of another alphabet with a mark' => ['Й', 'й', true];
        yield 'mark that changes the letter' => ['и', 'й', false];
        yield 'dot is not a wildcard' => ['a.c', 'abc', false];
        yield 'reserved characters' => ['.?+*|{}[]()"\\#@&<>~^$-/', 'x.?+*|{}[]()"\\#@&<>~^$-/y', true];
        yield 'space' => ['rue victor', 'Rue Victor Hugo', true];
        yield 'digits' => ['201', '2019', true];
        yield 'emoji' => ['🎉', 'Party 🎉!', true];
    }

    public function testEveryCharacterIsEscapedOrExpanded(): void
    {
        $this->assertSame('.*[eèéêëēėęěEÈÉÊËĒĖĘĚ]\.\*[bB]1.*', ContainsPattern::toRegexp('É.*b1'));
    }

    public function testARealisticTextOfTheMaximumLengthIsSearchable(): void
    {
        $text = 'Œuvres complètes de la bibliothèque générale 1900';
        $this->assertGreaterThanOrEqual(49, mb_strlen($text));
        $this->assertNotNull(ContainsPattern::toRegexp($text));
    }

    public function testATooLongExpressionIsRefused(): void
    {
        $this->assertNull(ContainsPattern::toRegexp(str_repeat('a', 50)));
    }
}
