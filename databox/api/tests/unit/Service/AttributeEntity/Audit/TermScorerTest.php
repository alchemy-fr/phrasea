<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\AttributeEntity\Audit;

use App\Service\Asset\Attribute\AttributeEntity\Audit\TermScorer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TermScorerTest extends TestCase
{
    public function testEveryMeasure(): void
    {
        // 0.5 × 10/20 + 0.25 × 1 + 0.25 × 0.8
        $score = TermScorer::score(12, 10, 8, 2, 0.70);
        $this->assertSame(1.0, $score['diversity']);
        $this->assertSame(0.8, $score['acceptance']);
        $this->assertSame(70, $score['score']);
        $this->assertSame([], $score['alerts']);
    }

    public function testTheWeightOfAMissingMeasureGoesToTheOthers(): void
    {
        // No sample: (0.5 × 1 + 0.25 × 0.5) / 0.75
        $this->assertSame(83, TermScorer::score(30, 30, 5, 5, null)['score']);
        // No decision either: the examples alone
        $this->assertSame(100, TermScorer::score(30, 30, 0, 0, null)['score']);
        $this->assertSame(50, TermScorer::score(10, 10, 0, 4, null)['score']);
        // Too few decisions to measure the acceptance
        $this->assertNull(TermScorer::score(10, 10, 0, 4, null)['acceptance']);
    }

    public function testBounds(): void
    {
        $this->assertSame(0, TermScorer::score(0, 0, 0, 0, null)['score']);
        $this->assertSame(100, TermScorer::score(500, 500, 50, 0, 0.1)['score']);
        $this->assertSame(0, TermScorer::score(0, 0, 0, 10, 0.99)['score']);
    }

    #[DataProvider('provideDiversity')]
    public function testDiversity(float $similarity, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, TermScorer::diversity($similarity), 0.0001);
    }

    /**
     * @return iterable<array{float, float}>
     */
    public static function provideDiversity(): iterable
    {
        yield [0.99, 0.0];
        yield [0.95, 0.0];
        yield [0.875, 0.5];
        yield [0.80, 1.0];
        yield [0.30, 1.0];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideAlerts')]
    public function testAlerts(int $values, int $examples, int $accepted, int $declined, ?float $similarity, bool $duplicate, array $expected): void
    {
        $this->assertSame($expected, TermScorer::score($values, $examples, $accepted, $declined, $similarity, $duplicate)['alerts']);
    }

    /**
     * @return iterable<string, array{int, int, int, int, ?float, bool, list<string>}>
     */
    public static function provideAlerts(): iterable
    {
        yield 'unused' => [0, 0, 0, 0, null, false, [TermScorer::ALERT_UNUSED]];
        yield 'few examples' => [6, 4, 0, 0, null, false, [TermScorer::ALERT_FEW_EXAMPLES]];
        yield 'enough examples' => [5, 5, 0, 0, null, false, []];
        yield 'low diversity' => [20, 20, 0, 0, 0.96, false, [TermScorer::ALERT_LOW_DIVERSITY]];
        yield 'heterogeneous' => [20, 20, 0, 0, 0.5, false, [TermScorer::ALERT_HETEROGENEOUS]];
        yield 'often declined' => [20, 20, 2, 3, null, false, [TermScorer::ALERT_OFTEN_DECLINED]];
        yield 'half accepted' => [20, 20, 3, 3, null, false, []];
        yield 'duplicate' => [20, 20, 0, 0, null, true, [TermScorer::ALERT_DUPLICATE]];
        yield 'all at once' => [3, 0, 0, 6, null, true, [TermScorer::ALERT_FEW_EXAMPLES, TermScorer::ALERT_OFTEN_DECLINED, TermScorer::ALERT_DUPLICATE]];
    }

    public function testMeanSimilarity(): void
    {
        $this->assertNull(TermScorer::meanSimilarity([[1.0, 0.0], [1.0, 0.0]]), 'too few vectors');
        $same = array_fill(0, 5, [3.0, 4.0]);
        $this->assertSame(1.0, TermScorer::meanSimilarity($same));

        $vectors = [[1.0, 0.0, 0.0], [0.0, 2.0, 0.0], [0.0, 0.0, 1.0], [1.0, 1.0, 0.0], [0.0, 0.0, -1.0]];
        $pairs = [];
        foreach ($vectors as $i => $a) {
            foreach ($vectors as $j => $b) {
                if ($j > $i) {
                    $dot = $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
                    $pairs[] = $dot / (sqrt($a[0] ** 2 + $a[1] ** 2 + $a[2] ** 2) * sqrt($b[0] ** 2 + $b[1] ** 2 + $b[2] ** 2));
                }
            }
        }
        $this->assertEqualsWithDelta(array_sum($pairs) / count($pairs), TermScorer::meanSimilarity($vectors), 0.0001);

        // Null vectors are left out
        $this->assertNull(TermScorer::meanSimilarity([...array_fill(0, 4, [1.0, 0.0]), [0.0, 0.0]]));
    }
}
