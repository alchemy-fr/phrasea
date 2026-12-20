<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\AttributeEntity\Audit;

use App\Service\Asset\Attribute\AttributeEntity\Audit\DuplicateTermDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DuplicateTermDetectorTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $terms
     *
     * @return list<array{ids: list<string>, reasons: list<string>}>
     */
    private static function detect(array $terms): array
    {
        $id = 0;

        return new DuplicateTermDetector()->detect(array_map(static function (array $term) use (&$id): array {
            return $term + ['id' => 't'.$id++];
        }, $terms));
    }

    #[DataProvider('provideNormalize')]
    public function testNormalize(string $label, string $expected): void
    {
        $this->assertSame($expected, DuplicateTermDetector::normalize($label));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function provideNormalize(): iterable
    {
        yield ['Île-de-France', 'de france ile'];
        yield ['  ÉTÉ ', 'ete'];
        yield ['Chiens', 'chien'];
        yield ['Bus', 'bus'];
        yield ['Glass', 'glass'];
        yield ['Paris, France', 'france pari'];
        yield ['Lot 1', '1 lot'];
        yield ['Lot 007', '7 lot'];
    }

    public function testSameNormalizedForm(): void
    {
        $groups = self::detect([
            ['value' => 'Île-de-France'],
            ['value' => 'ile de france'],
            ['value' => 'France (Île de)'],
            ['value' => 'Chats'],
            ['value' => 'chat'],
            ['value' => 'Dog'],
        ]);

        $this->assertSame([
            ['ids' => ['t0', 't1', 't2'], 'reasons' => [DuplicateTermDetector::REASON_SAME_FORM]],
            ['ids' => ['t3', 't4'], 'reasons' => [DuplicateTermDetector::REASON_SAME_FORM]],
        ], $groups);
    }

    public function testOneLetterApartFromFiveCharacters(): void
    {
        $groups = self::detect([
            ['value' => 'Montagne'],
            ['value' => 'Montagnee'],
            ['value' => 'Montagme'],
            ['value' => 'Motagne'],
            ['value' => 'Chat'],
            ['value' => 'Chas'],
            ['value' => 'Violet'],
            ['value' => 'Viollet'],
        ]);

        $this->assertSame([
            ['ids' => ['t0', 't1', 't2', 't3'], 'reasons' => [DuplicateTermDetector::REASON_ONE_LETTER]],
            ['ids' => ['t6', 't7'], 'reasons' => [DuplicateTermDetector::REASON_ONE_LETTER]],
        ], $groups, 'below 5 characters, one letter makes another word');
    }

    public function testNumbersTellTermsApart(): void
    {
        $this->assertSame([], self::detect([
            ['value' => 'Lot 1'],
            ['value' => 'Lot 2'],
            ['value' => 'Room 12'],
            ['value' => 'Room 13'],
            ['value' => 'Room 123'],
        ]));

        $this->assertSame([['ids' => ['t0', 't1'], 'reasons' => [DuplicateTermDetector::REASON_SAME_FORM]]], self::detect([
            ['value' => 'Lot 01'],
            ['value' => 'lot 1'],
        ]));
    }

    public function testHomonymsToldApartByTheirParentOrTheirNote(): void
    {
        $this->assertSame([], self::detect([
            ['value' => 'Saint-Denis', 'parentId' => 'reunion'],
            ['value' => 'Saint-Denis', 'parentId' => 'ile-de-france'],
            ['value' => 'Mercury', 'note' => 'planet'],
            ['value' => 'Mercury', 'note' => 'element'],
        ]));

        $this->assertSame([['ids' => ['t0', 't1'], 'reasons' => [DuplicateTermDetector::REASON_SAME_FORM]]], self::detect([
            ['value' => 'Saint-Denis', 'parentId' => 'reunion', 'note' => 'City'],
            ['value' => 'Saint Denis', 'parentId' => 'reunion', 'note' => 'city'],
            ['value' => 'Saint-Denis', 'parentId' => 'ile-de-france'],
        ]));
    }

    public function testSynonymOrTranslationOfAnotherTerm(): void
    {
        $groups = self::detect([
            ['value' => 'Dog', 'translations' => ['fr' => 'Chien']],
            ['value' => 'Chien'],
            ['value' => 'Car', 'synonyms' => ['en' => ['Automobile']]],
            ['value' => 'Automobiles'],
            ['value' => 'Cat', 'translations' => ['fr' => 'Chat']],
            ['value' => 'Kitten', 'synonyms' => ['fr' => ['Chat']]],
            ['value' => 'Bird', 'synonyms' => ['en' => ['Fowl']]],
            ['value' => 'Hen', 'synonyms' => ['en' => ['Fowl']]],
        ]);

        $this->assertSame([
            ['ids' => ['t0', 't1'], 'reasons' => [DuplicateTermDetector::REASON_SYNONYM]],
            ['ids' => ['t2', 't3'], 'reasons' => [DuplicateTermDetector::REASON_SYNONYM]],
            ['ids' => ['t4', 't5'], 'reasons' => [DuplicateTermDetector::REASON_SYNONYM]],
        ], $groups, 'two terms sharing a synonym are no duplicates');
    }

    public function testIsOneEditApart(): void
    {
        $this->assertTrue(DuplicateTermDetector::isOneEditApart('abcde', 'abxde'));
        $this->assertTrue(DuplicateTermDetector::isOneEditApart('abcde', 'abcdef'));
        $this->assertTrue(DuplicateTermDetector::isOneEditApart('abcdef', 'bcdef'));
        $this->assertTrue(DuplicateTermDetector::isOneEditApart('éabcd', 'eabcd'));
        $this->assertFalse(DuplicateTermDetector::isOneEditApart('abcde', 'abcde'));
        $this->assertFalse(DuplicateTermDetector::isOneEditApart('abcde', 'axcdy'));
        $this->assertFalse(DuplicateTermDetector::isOneEditApart('abcde', 'bacde'));
        $this->assertFalse(DuplicateTermDetector::isOneEditApart('abcde', 'abcdefg'));
    }

    public function testTenThousandTermsInAFewSeconds(): void
    {
        mt_srand(42);
        $letters = 'abcdefghijklmnopqrstuvwxyz';
        $terms = [];
        for ($i = 0; $i < 10000; ++$i) {
            $word = '';
            for ($j = 0, $length = mt_rand(4, 12); $j < $length; ++$j) {
                $word .= $letters[mt_rand(0, 25)];
            }
            $terms[] = ['id' => 't'.$i, 'value' => ucfirst($word).' '.($i % 7 ? 'Valley' : 'Lot '.$i), 'translations' => ['fr' => $word.' fr'], 'synonyms' => ['en' => [$word.' alias']]];
        }
        $terms[] = ['id' => 'copy', 'value' => mb_strtoupper($terms[0]['value'])];

        $start = microtime(true);
        $groups = new DuplicateTermDetector()->detect($terms);
        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertContains(['ids' => ['t0', 'copy'], 'reasons' => [DuplicateTermDetector::REASON_SAME_FORM]], $groups);
    }
}
