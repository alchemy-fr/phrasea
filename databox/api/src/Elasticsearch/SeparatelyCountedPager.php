<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Pagerfanta\Adapter\AdapterInterface;

/**
 * A page of hits whose total is counted by another request, given once it has been run.
 *
 * @template T
 *
 * @implements AdapterInterface<T>
 */
final class SeparatelyCountedPager implements AdapterInterface
{
    private ?int $nbResults = null;

    /**
     * @param AdapterInterface<T> $decorated
     */
    public function __construct(private readonly AdapterInterface $decorated)
    {
    }

    public function setNbResults(int $nbResults): void
    {
        $this->nbResults = $nbResults;
    }

    public function getNbResults(): int
    {
        return $this->nbResults ?? throw new \LogicException('The total of the search has not been counted yet');
    }

    public function getSlice($offset, $length): iterable
    {
        return $this->decorated->getSlice($offset, $length);
    }
}
