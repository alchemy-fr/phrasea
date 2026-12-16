<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Random text, drawn word by word.
 *
 * The words come from the public domain novels shipped with Faker, kept in reading order:
 * drawing a position gives each word its natural frequency (a Zipf distribution), which is what
 * a search index meets in real data. One word out of fifty is a made-up rare word, so that
 * the term dictionary keeps growing with the volume.
 *
 * Every word is made of letters only: the texts need no escaping, in COPY nor in JSON.
 */
final class Vocabulary
{
    public const array LOCALES = ['en', 'fr', 'de'];

    private const array SOURCES = [
        'en' => \Faker\Provider\en_US\Text::class,
        'fr' => \Faker\Provider\fr_FR\Text::class,
        'de' => \Faker\Provider\de_DE\Text::class,
    ];

    private const array ONSETS = ['b', 'br', 'c', 'ch', 'd', 'dr', 'f', 'g', 'gl', 'h', 'j', 'k', 'l', 'm', 'n', 'p', 'pr', 'r', 's', 'st', 't', 'tr', 'v', 'z'];
    private const array VOWELS = ['a', 'e', 'i', 'o', 'u', 'ou', 'ai'];

    public const array COUNTRIES = [
        ['France', 46.6, 2.4], ['Germany', 51.2, 10.4], ['Spain', 40.2, -3.6], ['Italy', 42.8, 12.8], ['Portugal', 39.6, -8.0],
        ['Belgium', 50.6, 4.6], ['Netherlands', 52.2, 5.3], ['Switzerland', 46.8, 8.2], ['Austria', 47.6, 14.1], ['Poland', 52.1, 19.4],
        ['Sweden', 62.0, 15.0], ['Norway', 61.0, 9.0], ['Denmark', 56.0, 9.5], ['Finland', 64.0, 26.0], ['Ireland', 53.2, -8.0],
        ['United Kingdom', 54.0, -2.5], ['Greece', 39.0, 22.0], ['Turkey', 39.0, 35.0], ['Morocco', 31.8, -7.1], ['Egypt', 26.8, 30.8],
        ['South Africa', -30.6, 22.9], ['Kenya', 0.2, 37.9], ['Senegal', 14.5, -14.5], ['India', 21.0, 78.0], ['China', 35.0, 103.0],
        ['Japan', 36.2, 138.2], ['South Korea', 36.5, 127.8], ['Vietnam', 16.0, 107.8], ['Thailand', 15.0, 101.0], ['Indonesia', -2.5, 118.0],
        ['Australia', -25.0, 134.0], ['New Zealand', -41.0, 174.0], ['Canada', 56.0, -106.0], ['United States', 39.8, -98.6], ['Mexico', 23.6, -102.5],
        ['Brazil', -10.0, -52.0], ['Argentina', -34.0, -64.0], ['Chile', -33.0, -71.0], ['Peru', -9.2, -75.0], ['Colombia', 4.6, -74.1],
    ];

    public const array CAMERAS = [
        ['Canon', 'EOS R5'], ['Canon', 'EOS 5D Mark IV'], ['Canon', 'EOS 90D'], ['Nikon', 'Z 7II'], ['Nikon', 'D850'], ['Nikon', 'Z 6III'],
        ['Sony', 'ILCE-7RM5'], ['Sony', 'ILCE-7M4'], ['Sony', 'ILCE-6700'], ['FUJIFILM', 'X-T5'], ['FUJIFILM', 'GFX100S'],
        ['Leica', 'Q3'], ['Panasonic', 'DC-S5M2'], ['OM Digital Solutions', 'OM-1'], ['Apple', 'iPhone 15 Pro'], ['Hasselblad', 'X2D 100C'],
    ];

    public const array AGENCIES = ['Northbeam Press', 'Linden Rowe', 'Fernhollow', 'Hollowtone', 'Altamira Pictures', 'Blue Heron Media', 'Quartz Images', 'Meridian Photo', 'Studio Vauban', 'Atelier Nord', 'Kestrel Wire', 'Open Archive'];

    public const array FIRST_NAMES = ['Alice', 'Bruno', 'Camille', 'David', 'Emma', 'Farid', 'Greta', 'Hugo', 'Ines', 'Jonas', 'Karim', 'Lea', 'Marco', 'Nora', 'Oscar', 'Paula', 'Quentin', 'Rosa', 'Samir', 'Tessa', 'Ulrich', 'Vera', 'Willem', 'Yara', 'Zoe'];

    private static ?self $instance = null;

    /** @var array<string, list<string>> words of each locale, in reading order */
    private array $tokens = [];

    /** @var array<string, int> highest position drawn for each locale: positions past the words give a rare word */
    private array $limits = [];

    /** @var list<string> distinct words, most frequent first */
    public readonly array $keywords;

    /** @var list<string> */
    public readonly array $people;

    /** @var list<string> */
    private array $syllables = [];

    private int $syllableMax;

    private function __construct()
    {
        foreach (self::ONSETS as $onset) {
            foreach (self::VOWELS as $vowel) {
                $this->syllables[] = $onset.$vowel;
            }
        }
        $this->syllableMax = count($this->syllables) - 1;

        foreach (self::SOURCES as $locale => $class) {
            $text = new \ReflectionProperty($class, 'baseText')->getValue();
            $end = stripos($text, 'End of the Project Gutenberg') ?: stripos($text, 'End of Project Gutenberg');
            if (false !== $end && $end > 0) {
                $text = substr($text, 0, $end);
            }
            $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
            $this->tokens[$locale] = $words;
            $this->limits[$locale] = (int) (count($words) * 1.02);
        }

        $frequencies = array_count_values(array_filter($this->tokens['en'], static fn (string $word): bool => strlen($word) > 3));
        arsort($frequencies);
        $this->keywords = array_slice(array_keys($frequencies), 0, 2500);

        $people = [];
        $syllableCount = count($this->syllables);
        for ($i = 0; $i < 600; ++$i) {
            $lastName = $this->syllables[($i * 7) % $syllableCount].$this->syllables[($i * 13 + 5) % $syllableCount].$this->syllables[($i * 29 + 11) % $syllableCount];
            $people[] = self::FIRST_NAMES[$i % count(self::FIRST_NAMES)].' '.ucfirst($lastName);
        }
        $this->people = $people;
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    public function rare(): string
    {
        $s = $this->syllables;
        $m = $this->syllableMax;

        return $s[mt_rand(0, $m)].$s[mt_rand(0, $m)].$s[mt_rand(0, $m)].(mt_rand(0, 1) ? $s[mt_rand(0, $m)] : '');
    }

    public function words(string $locale, int $count): string
    {
        $tokens = $this->tokens[$locale];
        $limit = $this->limits[$locale];
        $text = $tokens[mt_rand(0, $limit)] ?? $this->rare();
        while (--$count > 0) {
            $text .= ' '.($tokens[mt_rand(0, $limit)] ?? $this->rare());
        }

        return $text;
    }

    /**
     * Sentences totalling about the given number of words.
     */
    public function sentences(string $locale, int $words): string
    {
        $text = '';
        while ($words > 0) {
            $length = mt_rand(4, 18);
            $text .= ('' === $text ? '' : ' ').ucfirst($this->words($locale, $length)).'.';
            $words -= $length;
        }

        return $text;
    }

    public function title(string $locale = 'en'): string
    {
        return ucfirst($this->words($locale, mt_rand(2, 6)));
    }

    /**
     * A keyword: the most frequent ones come up far more often than the others.
     */
    public function keyword(): string
    {
        $max = count($this->keywords) - 1;

        return $this->keywords[min(mt_rand(0, $max), mt_rand(0, $max), mt_rand(0, $max))];
    }

    public function person(): string
    {
        $max = count($this->people) - 1;

        return $this->people[min(mt_rand(0, $max), mt_rand(0, $max))];
    }
}
