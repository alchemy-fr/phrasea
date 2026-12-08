<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance;

final readonly class RuleResult
{
    /**
     * @param string $verdict one of ComplianceScorer::RULE_VERDICTS
     */
    public function __construct(
        public string $name,
        public int $weight,
        public bool $blocking,
        public string $verdict,
        public string $explanation,
    ) {
    }

    public function isFailed(): bool
    {
        return ComplianceScorer::RULE_FAIL === $this->verdict;
    }

    /**
     * @return array{name: string, weight: int, blocking: bool, verdict: string, explanation: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'weight' => $this->weight,
            'blocking' => $this->blocking,
            'verdict' => $this->verdict,
            'explanation' => $this->explanation,
        ];
    }
}
