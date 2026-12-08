<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance;

final readonly class ComplianceResult
{
    /**
     * @param int|null     $score      0 to 100, null when no rule applies to the asset
     * @param string       $verdict    ComplianceScorer::COMPLIANT, NON_COMPLIANT or NOT_APPLICABLE
     * @param RuleResult[] $rules      in the order of the configuration
     * @param string[]     $unanswered the names of the rules without a valid answer, counted as not applicable
     */
    public function __construct(
        public ?int $score,
        public string $verdict,
        public int $threshold,
        public array $rules,
        public array $unanswered = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public function getFailedRuleNames(): array
    {
        return array_values(array_map(
            static fn (RuleResult $rule): string => $rule->name,
            array_filter($this->rules, static fn (RuleResult $rule): bool => $rule->isFailed()),
        ));
    }
}
