<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Doctrine\ServerTiming;

use Alchemy\CoreBundle\Listener\ServerTimingCollector;

/**
 * @internal
 */
final readonly class QueryTimer
{
    public function __construct(
        private ServerTimingCollector $collector,
        private string $name,
    ) {
    }

    /**
     * Runs the query, timed only while the collector records.
     *
     * @template T
     *
     * @param \Closure(): T $query
     *
     * @return T
     */
    public function time(\Closure $query): mixed
    {
        if (!$this->collector->isRecording()) {
            return $query();
        }

        $start = hrtime(true);
        try {
            return $query();
        } finally {
            $this->collector->add($this->name, (hrtime(true) - $start) / 1_000_000, 'queries');
        }
    }
}
