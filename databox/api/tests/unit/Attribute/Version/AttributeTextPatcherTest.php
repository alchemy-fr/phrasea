<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute\Version;

use App\Attribute\Version\AttributeTextPatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AttributeTextPatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textProvider(): iterable
    {
        yield 'one word' => ['The quick brown fox jumps over the lazy dog.', 'The quick red fox jumps over the lazy dog.'];
        yield 'UTF-8' => ['Été à Noël, ça coûte 5 € — 日本語のテキスト fin.', 'Hiver à Noël, ça coûte 7 € — 日本語のテキスト, fin !'];
        yield 'line breaks' => ["First line\nSecond line\r\nThird line\n", "First line\nSecond line changed\r\n\nThird line"];
        yield 'emptied' => ['Some text', ''];
        yield 'from empty' => ['', 'Some text'];

        $paragraph = str_repeat("Lorem ipsum dolor sit amet, consectetur adipiscing elit. Ça va très bien. \n", 600);
        $changed = substr_replace($paragraph, 'CHANGED', 20_000, 5);
        $changed = substr_replace($changed, 'ANOTHER ONE', 40_000, 0);
        yield 'tens of kilobytes' => [$paragraph, $changed];
    }

    #[DataProvider('textProvider')]
    public function testMakeThenApplyGivesTheExactText(string $from, string $to): void
    {
        $patcher = new AttributeTextPatcher();

        $patch = $patcher->make($from, $to);

        $this->assertSame($to, $patcher->apply($patch, $from));
        $this->assertSame($from, $patcher->apply($patcher->make($to, $from), $to));
    }

    public function testAPatchOfALongTextIsShorterThanTheText(): void
    {
        $patcher = new AttributeTextPatcher();
        $text = str_repeat('A long text with many words in it. ', 100);

        $patch = $patcher->make($text, substr_replace($text, 'few', 17, 4));

        $this->assertLessThan(strlen($text), strlen($patch));
    }

    public function testApplyOnAnotherTextFailsOrGivesAnotherHash(): void
    {
        $patcher = new AttributeTextPatcher();
        $from = 'The quick brown fox jumps over the lazy dog.';
        $to = 'The quick red fox jumps over the lazy dog.';
        $patch = $patcher->make($from, $to);

        $result = $patcher->apply($patch, 'Something completely different, with no fox at all in it.');

        if (null !== $result) {
            $this->assertNotSame(AttributeTextPatcher::hash($to), AttributeTextPatcher::hash($result));
        }
        $this->assertNull($patcher->apply('not a patch', $from));
    }

    public function testHunksAreFromThePointOfViewOfTheChange(): void
    {
        $patcher = new AttributeTextPatcher();
        $old = 'The quick brown fox jumps over the lazy dog.';
        $new = 'The quick red fox jumps over the lazy dog.';

        // The stored patch goes from the new text back to the old one
        $hunks = $patcher->toHunks($patcher->make($new, $old));

        $removed = implode('', array_column(array_filter($hunks, static fn (array $h): bool => AttributeTextPatcher::HUNK_REMOVED === $h['op']), 'text'));
        $added = implode('', array_column(array_filter($hunks, static fn (array $h): bool => AttributeTextPatcher::HUNK_ADDED === $h['op']), 'text'));
        $this->assertSame('brown', $removed);
        $this->assertSame('red', $added);
        $this->assertSame(AttributeTextPatcher::HUNK_EQUAL, $hunks[0]['op']);

        $rebuiltOld = implode('', array_map(static fn (array $h): string => AttributeTextPatcher::HUNK_ADDED === $h['op'] ? '' : $h['text'], $hunks));
        $this->assertStringContainsString('brown fox', $rebuiltOld);
    }

    public function testHunksOfSeveralPatchesAreSeparated(): void
    {
        $patcher = new AttributeTextPatcher();
        $old = str_repeat('word ', 200).'end';
        $new = 'WORD '.str_repeat('word ', 198).'word last';

        $hunks = $patcher->toHunks($patcher->make($new, $old));

        $this->assertContains(['op' => AttributeTextPatcher::HUNK_EQUAL, 'text' => AttributeTextPatcher::GAP], $hunks);
        $this->assertSame(['WORD', 'last'], array_column(array_values(array_filter($hunks, static fn (array $h): bool => AttributeTextPatcher::HUNK_ADDED === $h['op'])), 'text'));
    }

    public function testAnExactPatchIsOnlyMadeWhenItGivesTheTextBack(): void
    {
        $patcher = new AttributeTextPatcher();

        $patch = $patcher->makeExact('Une fête 🎉 réussie.', 'Une fête 🎊 réussie !');
        if (null !== $patch) {
            $this->assertSame('Une fête 🎊 réussie !', $patcher->apply($patch, 'Une fête 🎉 réussie.'));
        }

        $patch = $patcher->makeExact('Une fête réussie.', 'Une fête très réussie !');
        $this->assertNotNull($patch);
        $this->assertSame('Une fête très réussie !', $patcher->apply($patch, 'Une fête réussie.'));
    }
}
