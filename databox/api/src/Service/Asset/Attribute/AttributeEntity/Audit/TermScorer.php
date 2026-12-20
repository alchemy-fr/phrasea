<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute\AttributeEntity\Audit;

/**
 * Scores a term of an entity list from its measures, and raises its alerts.
 *
 * Score = 100 × (0.5 × min(1, examples / 20) + 0.25 × diversity + 0.25 × acceptance), a missing
 * measure (too few examples to sample, too few decisions, no image embedding) handing its weight
 * over to the others in proportion. The client explains this formula: keep it in sync.
 */
final class TermScorer
{
    final public const string ALERT_UNUSED = 'unused';
    final public const string ALERT_FEW_EXAMPLES = 'few_examples';
    final public const string ALERT_LOW_DIVERSITY = 'low_diversity';
    final public const string ALERT_HETEROGENEOUS = 'heterogeneous';
    final public const string ALERT_OFTEN_DECLINED = 'often_declined';
    final public const string ALERT_DUPLICATE = 'duplicate';

    final public const array ALERTS = [
        self::ALERT_UNUSED,
        self::ALERT_FEW_EXAMPLES,
        self::ALERT_LOW_DIVERSITY,
        self::ALERT_HETEROGENEOUS,
        self::ALERT_OFTEN_DECLINED,
        self::ALERT_DUPLICATE,
    ];

    /**
     * Validated values from which the examples measure is full.
     */
    final public const int EXAMPLES_TARGET = 20;

    /**
     * Below this number of validated values, the term has few examples, and its diversity is not measured.
     */
    final public const int MIN_EXAMPLES = 5;

    /**
     * Assets sampled to measure the diversity of the examples.
     */
    final public const int SAMPLE_SIZE = 20;

    /**
     * Mean similarity of the sampled images at which the diversity is null (and above which it is low)...
     */
    final public const float SIMILARITY_NO_DIVERSITY = 0.95;

    /**
     * ...and at which, or below which, it is full.
     */
    final public const float SIMILARITY_FULL_DIVERSITY = 0.80;

    /**
     * Below this mean similarity, the examples look like different things.
     */
    final public const float SIMILARITY_HETEROGENEOUS = 0.55;

    /**
     * Decisions on the AI suggestions (accepted + declined) from which the acceptance is measured.
     */
    final public const int MIN_DECISIONS = 5;

    /**
     * Below this acceptance rate, the AI suggestions of the term are often declined.
     */
    final public const float ACCEPTANCE_LOW = 0.5;

    final public const float WEIGHT_EXAMPLES = 0.5;
    final public const float WEIGHT_DIVERSITY = 0.25;
    final public const float WEIGHT_ACCEPTANCE = 0.25;

    /**
     * @param int        $values     the attribute values holding the term, validated or not
     * @param int        $examples   the validated ones
     * @param int        $accepted   the AI values accepted by a user
     * @param int        $declined   the declined AI suggestions
     * @param float|null $similarity the mean similarity of the images of a sample of its examples, if measured
     * @param bool       $duplicate  whether the term probably duplicates another one
     *
     * @return array{diversity: float|null, acceptance: float|null, score: int, alerts: list<string>}
     */
    public static function score(int $values, int $examples, int $accepted, int $declined, ?float $similarity, bool $duplicate = false): array
    {
        $diversity = null !== $similarity ? self::diversity($similarity) : null;
        $acceptance = self::acceptance($accepted, $declined);

        $weighted = self::WEIGHT_EXAMPLES * min(1.0, max(0, $examples) / self::EXAMPLES_TARGET);
        $weights = self::WEIGHT_EXAMPLES;
        if (null !== $diversity) {
            $weighted += self::WEIGHT_DIVERSITY * $diversity;
            $weights += self::WEIGHT_DIVERSITY;
        }
        if (null !== $acceptance) {
            $weighted += self::WEIGHT_ACCEPTANCE * $acceptance;
            $weights += self::WEIGHT_ACCEPTANCE;
        }

        $alerts = [];
        if ($values <= 0) {
            $alerts[] = self::ALERT_UNUSED;
        } elseif ($examples < self::MIN_EXAMPLES) {
            $alerts[] = self::ALERT_FEW_EXAMPLES;
        }
        if (null !== $similarity) {
            if ($similarity > self::SIMILARITY_NO_DIVERSITY) {
                $alerts[] = self::ALERT_LOW_DIVERSITY;
            } elseif ($similarity < self::SIMILARITY_HETEROGENEOUS) {
                $alerts[] = self::ALERT_HETEROGENEOUS;
            }
        }
        if (null !== $acceptance && $acceptance < self::ACCEPTANCE_LOW) {
            $alerts[] = self::ALERT_OFTEN_DECLINED;
        }
        if ($duplicate) {
            $alerts[] = self::ALERT_DUPLICATE;
        }

        return [
            'diversity' => $diversity,
            'acceptance' => $acceptance,
            'score' => (int) round(100 * $weighted / $weights),
            'alerts' => $alerts,
        ];
    }

    /**
     * 1 at SIMILARITY_FULL_DIVERSITY or below, 0 at SIMILARITY_NO_DIVERSITY or above, linear in between.
     */
    public static function diversity(float $similarity): float
    {
        $ratio = (self::SIMILARITY_NO_DIVERSITY - $similarity) / (self::SIMILARITY_NO_DIVERSITY - self::SIMILARITY_FULL_DIVERSITY);

        return round(max(0.0, min(1.0, $ratio)), 4);
    }

    /**
     * The share of the decided AI suggestions that were accepted, from MIN_DECISIONS decisions.
     */
    public static function acceptance(int $accepted, int $declined): ?float
    {
        $decisions = $accepted + $declined;
        if ($decisions < self::MIN_DECISIONS) {
            return null;
        }

        return round($accepted / $decisions, 4);
    }

    /**
     * The mean cosine similarity of every pair of vectors (of the same model and dimensions), computed
     * from the sum of the normalized vectors: |Σu|² = n + Σ_{i≠j} u_i·u_j. Null below MIN_EXAMPLES vectors.
     *
     * @param list<list<float>> $vectors
     */
    public static function meanSimilarity(array $vectors): ?float
    {
        $sum = [];
        $n = 0;
        foreach ($vectors as $vector) {
            $norm = 0.0;
            foreach ($vector as $x) {
                $norm += $x * $x;
            }
            if ($norm <= 0.0) {
                continue;
            }
            $norm = sqrt($norm);
            if ([] === $sum) {
                $sum = array_fill(0, count($vector), 0.0);
            } elseif (count($vector) !== count($sum)) {
                continue;
            }
            foreach ($vector as $i => $x) {
                $sum[$i] += $x / $norm;
            }
            ++$n;
        }
        if ($n < self::MIN_EXAMPLES) {
            return null;
        }

        $squared = 0.0;
        foreach ($sum as $x) {
            $squared += $x * $x;
        }

        return round(max(-1.0, min(1.0, ($squared - $n) / ($n * ($n - 1)))), 4);
    }
}
