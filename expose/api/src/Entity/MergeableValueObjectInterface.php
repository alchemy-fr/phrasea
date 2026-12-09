<?php

declare(strict_types=1);

namespace App\Entity;

interface MergeableValueObjectInterface
{
    /**
     * @param static $object
     */
    public function mergeWith(self $object): static;
}
