<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Ai\Describer;

use App\Integration\Ai\Describer\EntityShortlister;
use App\Repository\Core\AttributeEntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EntityShortlisterTest extends TestCase
{
    /**
     * @param string[] $candidates
     * @param string[] $expected
     */
    #[DataProvider('getCases')]
    public function testTheClosestTermsAreKeptTheBestFirst(array $candidates, array $expected): void
    {
        $rows = [
            self::row('boat', 'Bateau à voile', ['en' => 'Sailboat']),
            self::row('port', 'Port de pêche', ['en' => 'Fishing harbour'], ['en' => ['Fishing port']]),
            self::row('lake', 'Lac de montagne'),
            self::row('church', 'Église'),
            self::row('1950', '1950'),
            self::row('map', 'Carte'),
        ];

        $this->assertSame($expected, $this->createShortlister()->rank($rows, $candidates));
    }

    /**
     * @return iterable<string, array{string[], string[]}>
     */
    public static function getCases(): iterable
    {
        yield 'same term, accents and case aside' => [['EGLISE'], ['church']];
        yield 'translation' => [['sailboat'], ['boat']];
        yield 'synonym before common words' => [['fishing port', 'bateau'], ['port', 'boat']];
        yield 'plural' => [['Lacs'], ['lake']];
        yield 'spelling' => [['Eglisse'], ['church']];
        yield 'the short words do not count' => [['coucher de soleil'], []];
        yield 'number' => [['1950'], ['1950']];
        yield 'nothing' => [['', '  ', '!'], []];
    }

    public function testTheShortlistIsLimited(): void
    {
        $rows = [];
        for ($i = 0; $i < 300; ++$i) {
            $rows[] = self::row('id-'.$i, 'Boat '.$i);
        }
        $rows[] = self::row('exact', 'Boat');

        $ids = $this->createShortlister()->rank($rows, ['boat']);

        $this->assertCount(EntityShortlister::MAX_SHORTLIST, $ids);
        $this->assertSame('exact', $ids[0]);
    }

    private function createShortlister(): EntityShortlister
    {
        return new EntityShortlister($this->createStub(AttributeEntityRepository::class));
    }

    /**
     * @param array<string, string>|null       $translations
     * @param array<string, list<string>>|null $synonyms
     *
     * @return array{id: string, value: string, translations: ?array<string, string>, synonyms: ?array<string, list<string>>}
     */
    private static function row(string $id, string $value, ?array $translations = null, ?array $synonyms = null): array
    {
        return ['id' => $id, 'value' => $value, 'translations' => $translations, 'synonyms' => $synonyms];
    }
}
