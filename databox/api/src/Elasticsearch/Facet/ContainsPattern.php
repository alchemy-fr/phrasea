<?php

declare(strict_types=1);

namespace App\Elasticsearch\Facet;

/**
 * Finds a text anywhere in a value, whatever the case and the accents of both.
 */
final class ContainsPattern
{
    /**
     * The default index.max_regex_length of Elasticsearch.
     */
    public const int MAX_REGEXP_LENGTH = 1000;

    /**
     * The lowercase variants of each unaccented letter.
     */
    private const array ACCENTS = [
        'a' => 'àáâãäåāăą',
        'c' => 'çćč',
        'd' => 'ďđ',
        'e' => 'èéêëēėęě',
        'g' => 'ğģ',
        'i' => 'ìíîïīį',
        'l' => 'ĺľł',
        'n' => 'ñńň',
        'o' => 'òóôõöøōő',
        'r' => 'ŕř',
        's' => 'śşšș',
        't' => 'ťţț',
        'u' => 'ùúûüūůűų',
        'y' => 'ýÿ',
        'z' => 'źżž',
    ];

    private const array LIGATURES = [
        'ae' => 'æ',
        'oe' => 'œ',
        'ss' => 'ß',
    ];

    /**
     * @var array<string, string>|null
     */
    private static ?array $folding = null;

    /**
     * The Lucene regular expression matching the values that contain the text, null when it would be too long.
     */
    public static function toRegexp(string $text): ?string
    {
        $chars = mb_str_split(self::fold($text));
        $regexp = '';
        for ($i = 0, $count = \count($chars); $i < $count; ++$i) {
            $pair = $chars[$i].($chars[$i + 1] ?? '');
            if (isset(self::LIGATURES[$pair])) {
                $regexp .= sprintf('(%s%s|%s)', self::charClass($chars[$i]), self::charClass($chars[$i + 1]), self::charClass(self::LIGATURES[$pair]));
                ++$i;
            } else {
                $regexp .= self::charClass($chars[$i]);
            }
        }
        $regexp = '.*'.$regexp.'.*';

        return mb_strlen($regexp) <= self::MAX_REGEXP_LENGTH ? $regexp : null;
    }

    public static function matches(string $value, string $text): bool
    {
        return str_contains(self::fold($value), self::fold($text));
    }

    private static function fold(string $text): string
    {
        if (null === self::$folding) {
            self::$folding = array_flip(self::LIGATURES);
            foreach (self::ACCENTS as $letter => $variants) {
                foreach (mb_str_split($variants) as $variant) {
                    self::$folding[$variant] = $letter;
                }
            }
        }

        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return strtr(mb_convert_case(false !== $normalized ? $normalized : $text, MB_CASE_LOWER_SIMPLE), self::$folding);
    }

    private static function charClass(string $char): string
    {
        if (1 !== preg_match('/^[\p{L}\p{N}]$/u', $char)) {
            return '\\'.$char;
        }

        $variants = $char.(self::ACCENTS[$char] ?? '');
        $chars = array_unique([
            ...mb_str_split($variants),
            ...mb_str_split(mb_convert_case($variants, MB_CASE_UPPER_SIMPLE)),
        ]);

        return 1 === \count($chars) ? $char : '['.implode('', $chars).']';
    }
}
