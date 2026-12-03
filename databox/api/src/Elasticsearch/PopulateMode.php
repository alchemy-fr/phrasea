<?php

declare(strict_types=1);

namespace App\Elasticsearch;

/**
 * How the populate run by this process fills its indices, as asked on the command line
 * (see PopulateSwitchFirstOptionListener).
 */
final class PopulateMode
{
    private bool $switchFirst = false;

    /**
     * The alias is switched to the new, empty index before it is filled: searches see an
     * index with the right mapping that fills up, instead of the old one until the end.
     */
    public function setSwitchFirst(bool $switchFirst): void
    {
        $this->switchFirst = $switchFirst;
    }

    public function isSwitchFirst(): bool
    {
        return $this->switchFirst;
    }
}
