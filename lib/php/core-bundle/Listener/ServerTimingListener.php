<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Listener;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tells where the time of a request goes: a Server-Timing header (shown by the browser
 * devtools) and a warning for the requests slower than SLOW_REQUEST_LOG_THRESHOLD_MS.
 *
 * The header and the backend timings (in the header and in the slow request log) only exist
 * with SERVER_TIMING_ENABLED, which starts the recording of the collector for the main request;
 * SERVER_TIMING_DB_ENABLED adds the SQL queries to them. Disabled, nothing is timed.
 *
 * The "app" duration starts when PHP gets the request: the time spent waiting for a free
 * PHP-FPM worker is not in it, compare it to the upstream time logged by NGINX.
 */
#[AsEventListener(KernelEvents::REQUEST, method: 'onRequest', priority: 4096)]
#[AsEventListener(KernelEvents::RESPONSE, method: 'onResponse', priority: -1000)]
#[AsEventListener(KernelEvents::TERMINATE, method: 'onTerminate', priority: -2048)]
final readonly class ServerTimingListener
{
    public function __construct(
        private ServerTimingCollector $collector,
        private LoggerInterface $logger,
        #[Autowire('%env(int:SLOW_REQUEST_LOG_THRESHOLD_MS)%')]
        private int $slowRequestThresholdMs,
        #[Autowire('%env(bool:SERVER_TIMING_ENABLED)%')]
        private bool $enabled,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($this->enabled && $event->isMainRequest()) {
            $this->collector->start();
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest()) {
            return;
        }

        $metrics = [sprintf('app;dur=%.1f', $this->getDuration($event->getRequest()))];
        foreach ($this->collector->getEntries() as $name => $entry) {
            $metric = sprintf('%s;dur=%.1f', $name, $entry['dur']);
            if (null !== $entry['desc']) {
                $metric .= sprintf(';desc="%d %s"', $entry['count'], $entry['desc']);
            }
            $metrics[] = $metric;
        }

        $event->getResponse()->headers->set('Server-Timing', implode(', ', $metrics), false);
    }

    public function onTerminate(TerminateEvent $event): void
    {
        try {
            $this->logSlowRequest($event);
        } finally {
            $this->collector->stop();
        }
    }

    private function logSlowRequest(TerminateEvent $event): void
    {
        if ($this->slowRequestThresholdMs <= 0) {
            return;
        }

        $request = $event->getRequest();
        $duration = $this->getDuration($request);
        if ($duration < $this->slowRequestThresholdMs) {
            return;
        }

        // The query string is left out: it may hold the terms of a search.
        $context = [
            'method' => $request->getMethod(),
            'route' => $request->attributes->get('_route'),
            'path' => $request->getPathInfo(),
            'status' => $event->getResponse()->getStatusCode(),
            'duration_ms' => (int) round($duration),
        ];

        if ($this->enabled) {
            $timings = [];
            foreach ($this->collector->getEntries() as $name => $entry) {
                $timings[$name] = [
                    'duration_ms' => (int) round($entry['dur']),
                    'count' => $entry['count'],
                ];
            }
            $context['timings'] = $timings;
        }

        $context['memory_peak'] = memory_get_peak_usage();

        $this->logger->warning('Slow request', $context);
    }

    private function getDuration(Request $request): float
    {
        $start = (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(true));

        return max(0.0, (microtime(true) - $start) * 1000);
    }
}
