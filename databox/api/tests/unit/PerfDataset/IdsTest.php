<?php

declare(strict_types=1);

namespace App\Tests\Unit\PerfDataset;

use App\PerfDataset\Ids;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Validation;

final class IdsTest extends TestCase
{
    public function testIdsAreStrictUuids(): void
    {
        $ids = new Ids(1);
        $validator = Validation::createValidator();
        foreach ([$ids->id(Ids::ASSET, 0), $ids->id(Ids::ASSET, 299_999_999, 255), $ids->next('share'), $ids->nextOf(Ids::COLLECTION)] as $id) {
            $this->assertCount(0, $validator->validate($id, new Uuid(versions: [Uuid::V4_RANDOM])), $id);
        }
    }

    public function testIdsGrowWithTheIndex(): void
    {
        $ids = new Ids(7);
        $previous = '';
        foreach ([0, 1, 4095, 4096, 16_777_215, 16_777_216, 299_999_999, 1_099_511_627_775] as $index) {
            $id = $ids->id(Ids::ASSET, $index);
            $this->assertGreaterThan(0, strcmp($id, $previous));
            $previous = $id;
        }
    }

    public function testNoCollisionBetweenTablesSeedsRowsAndSpaces(): void
    {
        $ids = [];
        foreach ([1, 2] as $seed) {
            foreach ([Ids::ASSET, Ids::FILE, Ids::ATTRIBUTE] as $table) {
                foreach ([0, 1, 250_000] as $index) {
                    foreach ([0, 1, 255] as $row) {
                        $ids[] = new Ids($seed)->id($table, $index, $row);
                    }
                }
            }
            foreach ([0, 1] as $space) {
                $counters = new Ids($seed, $space);
                foreach (['share', 'basket', 'thread'] as $counter) {
                    $ids[] = $counters->next($counter);
                    $ids[] = $counters->next($counter);
                }
                $ids[] = $counters->nextOf(Ids::STATIC_FILE);
            }
        }

        $this->assertCount(count($ids), array_unique($ids));
    }

    public function testNthIsTheIdGivenByTheCounter(): void
    {
        $ids = new Ids(3);
        $given = [$ids->next('webhook'), $ids->next('webhook'), $ids->next('webhook')];

        $this->assertSame($given[0], Ids::nth(3, 'webhook', 0));
        $this->assertSame($given[2], Ids::nth(3, 'webhook', 2));
        $this->assertNotSame($given[2], Ids::nth(3, 'webhook', 2, 1));
    }
}
