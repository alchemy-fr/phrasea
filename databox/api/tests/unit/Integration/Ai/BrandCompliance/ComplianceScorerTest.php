<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Ai\BrandCompliance;

use App\Integration\Ai\BrandCompliance\ComplianceScorer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComplianceScorerTest extends TestCase
{
    private const array RULES = [
        ['name' => 'Logo', 'weight' => 3, 'blocking' => false],
        ['name' => 'Colors', 'weight' => 1, 'blocking' => false],
        ['name' => 'Legal mention', 'weight' => 1, 'blocking' => true],
    ];

    /**
     * @param array<string, string|null> $verdicts by rule key, null for a missing answer
     * @param string[]                   $failed
     */
    #[DataProvider('provideCases')]
    public function testTheScoreAndTheVerdict(array $verdicts, int $threshold, ?int $expectedScore, string $expectedVerdict, array $failed): void
    {
        $answer = [];
        foreach ($verdicts as $key => $verdict) {
            if (null !== $verdict) {
                $answer[$key] = ['verdict' => $verdict, 'explanation' => 'Because'];
            }
        }

        $result = new ComplianceScorer()->score(self::RULES, $answer, $threshold);

        $this->assertSame($expectedScore, $result->score);
        $this->assertSame($expectedVerdict, $result->verdict);
        $this->assertSame($threshold, $result->threshold);
        $this->assertSame($failed, $result->getFailedRuleNames());
        $this->assertCount(3, $result->rules);
    }

    /**
     * @return iterable<string, array{array<string, string|null>, int, int|null, string, list<string>}>
     */
    public static function provideCases(): iterable
    {
        yield 'all pass' => [['r1' => 'pass', 'r2' => 'pass', 'r3' => 'pass'], 80, 100, ComplianceScorer::COMPLIANT, []];
        yield 'weights' => [['r1' => 'pass', 'r2' => 'fail', 'r3' => 'pass'], 70, 80, ComplianceScorer::COMPLIANT, ['Colors']];
        yield 'threshold exact' => [['r1' => 'pass', 'r2' => 'fail', 'r3' => 'pass'], 80, 80, ComplianceScorer::COMPLIANT, ['Colors']];
        yield 'below the threshold' => [['r1' => 'pass', 'r2' => 'fail', 'r3' => 'pass'], 81, 80, ComplianceScorer::NON_COMPLIANT, ['Colors']];
        yield 'heavy failure' => [['r1' => 'fail', 'r2' => 'pass', 'r3' => 'pass'], 80, 40, ComplianceScorer::NON_COMPLIANT, ['Logo']];
        yield 'not applicable excluded' => [['r1' => 'pass', 'r2' => 'not_applicable', 'r3' => 'not_applicable'], 80, 100, ComplianceScorer::COMPLIANT, []];
        yield 'blocking failure above the threshold' => [['r1' => 'pass', 'r2' => 'pass', 'r3' => 'fail'], 50, 80, ComplianceScorer::NON_COMPLIANT, ['Legal mention']];
        yield 'no applicable rule' => [['r1' => 'not_applicable', 'r2' => 'not_applicable', 'r3' => 'not_applicable'], 80, null, ComplianceScorer::NOT_APPLICABLE, []];
        yield 'missing answer' => [['r1' => 'pass', 'r2' => null, 'r3' => 'pass'], 80, 100, ComplianceScorer::COMPLIANT, []];
        yield 'unknown verdict' => [['r1' => 'fail', 'r2' => 'maybe', 'r3' => 'pass'], 80, 25, ComplianceScorer::NON_COMPLIANT, ['Logo']];
        yield 'nothing answered' => [[], 80, null, ComplianceScorer::NOT_APPLICABLE, []];
        yield 'zero threshold' => [['r1' => 'fail', 'r2' => 'fail', 'r3' => 'pass'], 0, 20, ComplianceScorer::COMPLIANT, ['Logo', 'Colors']];
    }

    public function testTheUnansweredRulesAreReported(): void
    {
        $result = new ComplianceScorer()->score(self::RULES, [
            'r1' => ['verdict' => ' PASS ', 'explanation' => ' Visible '],
            'r2' => 'pass',
            'r3' => ['verdict' => 'unclear', 'explanation' => 'Hard to say'],
        ], 80);

        $this->assertSame(['Colors', 'Legal mention'], $result->unanswered);
        $this->assertSame([
            ['name' => 'Logo', 'weight' => 3, 'blocking' => false, 'verdict' => 'pass', 'explanation' => 'Visible'],
            ['name' => 'Colors', 'weight' => 1, 'blocking' => false, 'verdict' => 'not_applicable', 'explanation' => ''],
            ['name' => 'Legal mention', 'weight' => 1, 'blocking' => true, 'verdict' => 'not_applicable', 'explanation' => 'Hard to say'],
        ], array_map(static fn ($rule): array => $rule->toArray(), $result->rules));
    }

    public function testTheWeightDefaultsToOne(): void
    {
        $result = new ComplianceScorer()->score([['name' => 'A'], ['name' => 'B']], [
            'r1' => ['verdict' => 'pass', 'explanation' => ''],
            'r2' => ['verdict' => 'fail', 'explanation' => ''],
        ], 50);

        $this->assertSame(50, $result->score);
        $this->assertSame(ComplianceScorer::COMPLIANT, $result->verdict);
    }
}
