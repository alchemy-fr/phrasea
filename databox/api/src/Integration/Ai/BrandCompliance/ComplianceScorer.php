<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance;

/**
 * Turns the verdicts of the model, rule by rule, into a score and a verdict: the model never gives
 * a number.
 */
final class ComplianceScorer
{
    final public const string COMPLIANT = 'compliant';
    final public const string NON_COMPLIANT = 'non_compliant';
    final public const string NOT_APPLICABLE = 'not_applicable';

    final public const string RULE_PASS = 'pass';
    final public const string RULE_FAIL = 'fail';
    final public const string RULE_NOT_APPLICABLE = 'not_applicable';

    final public const array RULE_VERDICTS = [
        self::RULE_PASS,
        self::RULE_FAIL,
        self::RULE_NOT_APPLICABLE,
    ];

    /**
     * The property of the answered object holding the verdict of a rule.
     */
    public static function getRuleKey(int $index): string
    {
        return 'r'.($index + 1);
    }

    /**
     * @param array<int, array{name: string, weight?: int, blocking?: bool}> $rules
     * @param array<string, mixed>                                           $answer the object answered by the model, a {verdict, explanation} object by rule key
     */
    public function score(array $rules, array $answer, int $threshold): ComplianceResult
    {
        $results = [];
        $unanswered = [];
        $passWeight = 0;
        $applicableWeight = 0;
        $blockingFailure = false;
        foreach (array_values($rules) as $i => $rule) {
            $key = self::getRuleKey($i);
            $weight = max(1, (int) ($rule['weight'] ?? 1));
            $blocking = (bool) ($rule['blocking'] ?? false);

            $item = $answer[$key] ?? null;
            $verdict = is_array($item) && is_string($item['verdict'] ?? null) ? strtolower(trim($item['verdict'])) : null;
            $explanation = is_array($item) && is_string($item['explanation'] ?? null) ? trim($item['explanation']) : '';
            if (!in_array($verdict, self::RULE_VERDICTS, true)) {
                $unanswered[] = (string) $rule['name'];
                $verdict = self::RULE_NOT_APPLICABLE;
            }

            if (self::RULE_NOT_APPLICABLE !== $verdict) {
                $applicableWeight += $weight;
                if (self::RULE_PASS === $verdict) {
                    $passWeight += $weight;
                } elseif ($blocking) {
                    $blockingFailure = true;
                }
            }

            $results[] = new RuleResult((string) $rule['name'], $weight, $blocking, $verdict, $explanation);
        }

        if (0 === $applicableWeight) {
            return new ComplianceResult(null, self::NOT_APPLICABLE, $threshold, $results, $unanswered);
        }

        $score = (int) round(100 * $passWeight / $applicableWeight);
        $verdict = $blockingFailure || $score < $threshold ? self::NON_COMPLIANT : self::COMPLIANT;

        return new ComplianceResult($score, $verdict, $threshold, $results, $unanswered);
    }
}
