<?php

declare(strict_types=1);

namespace App\Tests\Unit\PerfDataset;

use App\PerfDataset\Vocabulary;
use PHPUnit\Framework\TestCase;

final class VocabularyTest extends TestCase
{
    public function testTextIsDrawnWordByWord(): void
    {
        $vocabulary = Vocabulary::get();
        mt_srand(1);

        $descriptions = [];
        for ($i = 0; $i < 300; ++$i) {
            $descriptions[] = $vocabulary->sentences('en', 60);
        }

        $this->assertCount(300, array_unique($descriptions));
        $words = str_word_count(implode(' ', $descriptions), 1);
        // Real words dominate, the long tail keeps growing with the volume
        $this->assertGreaterThan(1500, count(array_unique($words)));
    }

    public function testSameSeedGivesSameText(): void
    {
        $vocabulary = Vocabulary::get();
        mt_srand(42);
        $first = [$vocabulary->words('fr', 12), $vocabulary->title('de'), $vocabulary->keyword(), $vocabulary->person()];
        mt_srand(42);
        $second = [$vocabulary->words('fr', 12), $vocabulary->title('de'), $vocabulary->keyword(), $vocabulary->person()];

        $this->assertSame($first, $second);
    }

    public function testLocalesHaveTheirOwnWords(): void
    {
        $vocabulary = Vocabulary::get();
        mt_srand(3);
        $texts = [];
        foreach (Vocabulary::LOCALES as $locale) {
            $texts[$locale] = array_unique(explode(' ', strtolower($vocabulary->words($locale, 400))));
        }

        $this->assertLessThan(0.5, count(array_intersect($texts['en'], $texts['fr'])) / count($texts['en']));
        $this->assertLessThan(0.5, count(array_intersect($texts['en'], $texts['de'])) / count($texts['en']));
    }

    public function testGeneratedTextNeedsNoEscaping(): void
    {
        $vocabulary = Vocabulary::get();
        mt_srand(5);
        $text = '';
        foreach (Vocabulary::LOCALES as $locale) {
            $text .= $vocabulary->sentences($locale, 2000).$vocabulary->title($locale).$vocabulary->words($locale, 500);
        }
        $text .= implode('', $vocabulary->keywords).implode('', $vocabulary->people);
        for ($i = 0; $i < 200; ++$i) {
            $text .= $vocabulary->rare();
        }

        // Written as is in COPY rows and in hand-built JSON
        $this->assertSame(0, preg_match('/[\\\\"\t\r\n\x00-\x1F]/', $text));
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
    }

    public function testKeywordsAreDistinct(): void
    {
        $keywords = Vocabulary::get()->keywords;

        $this->assertGreaterThanOrEqual(2000, count($keywords));
        $this->assertCount(count($keywords), array_unique($keywords));
    }
}
