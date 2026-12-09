<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\MergeableValueObjectInterface;

abstract class AbstractOptions implements \JsonSerializable, MergeableValueObjectInterface
{
    /**
     * @param array<string, mixed>|null $options
     */
    final public function __construct(?array $options = null)
    {
        if (null !== $options) {
            $this->fromJson($options);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    abstract public function fromJson(array $options): void;

    /**
     * @return array<string, mixed>
     */
    abstract public function jsonSerialize(): array;

    /**
     * @param static $object
     */
    public function mergeWith(MergeableValueObjectInterface $object): static
    {
        return new static(array_merge(array_filter($this->jsonSerialize()), array_filter($object->jsonSerialize())));
    }
}
