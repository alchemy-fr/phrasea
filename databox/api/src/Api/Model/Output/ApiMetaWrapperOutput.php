<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

/**
 * @implements \IteratorAggregate<array-key, mixed>
 */
class ApiMetaWrapperOutput implements \IteratorAggregate
{
    /**
     * @var array<string, mixed>
     */
    private array $meta = [];

    /**
     * @param \Traversable<array-key, mixed> $result
     */
    public function __construct(private readonly \Traversable $result)
    {
    }

    /**
     * @return \Traversable<array-key, mixed>
     */
    public function getResult(): iterable
    {
        return $this->result;
    }

    /**
     * The same metadata over another result.
     *
     * @param \Traversable<array-key, mixed> $result
     */
    public function withResult(\Traversable $result): self
    {
        $wrapper = new self($result);
        $wrapper->meta = $this->meta;

        return $wrapper;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    public function setMeta(string $key, mixed $value): void
    {
        $this->meta[$key] = $value;
    }

    /**
     * @return \Traversable<array-key, mixed>
     */
    public function getIterator(): \Traversable
    {
        return $this->result;
    }
}
