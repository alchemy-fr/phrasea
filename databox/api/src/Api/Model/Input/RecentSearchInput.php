<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class RecentSearchInput
{
    final public const int MAX_QUERY_LENGTH = 1000;
    final public const int MAX_CONDITIONS = 30;
    final public const int MAX_CONDITION_LENGTH = 4000;
    final public const int MAX_SORT_BY = 30;

    #[Assert\Length(max: self::MAX_QUERY_LENGTH)]
    public ?string $query = null;

    /**
     * The AQL conditions: {id, query, inversed?, disabled?}.
     *
     * @var array<mixed>
     */
    #[Assert\Count(max: self::MAX_CONDITIONS)]
    public array $conditions = [];

    /**
     * The sort: {a, w, g}.
     *
     * @var array<mixed>
     */
    #[Assert\Count(max: self::MAX_SORT_BY)]
    #[Assert\All([new Assert\Type('array')])]
    public array $sortBy = [];

    #[Assert\Callback]
    public function validateSearch(ExecutionContextInterface $context): void
    {
        $active = false;
        foreach (array_values($this->conditions) as $i => $condition) {
            $query = \is_array($condition) ? ($condition['query'] ?? null) : null;
            if (!\is_string($query)) {
                $context->buildViolation('A condition must have a "query" string.')
                    ->atPath(sprintf('conditions[%d]', $i))
                    ->addViolation();

                continue;
            }
            if (mb_strlen($query) > self::MAX_CONDITION_LENGTH) {
                $context->buildViolation('A condition cannot be longer than {{ limit }} characters.')
                    ->setParameter('{{ limit }}', (string) self::MAX_CONDITION_LENGTH)
                    ->atPath(sprintf('conditions[%d].query', $i))
                    ->addViolation();
            }
            if ('' !== trim($query) && empty($condition['disabled'])) {
                $active = true;
            }
        }

        if (!$active && '' === trim((string) $this->query)) {
            $context->buildViolation('A search needs a text or an active condition.')
                ->atPath('query')
                ->addViolation();
        }
    }
}
