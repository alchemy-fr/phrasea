<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use FOS\ElasticaBundle\Event\ElasticaRequestExceptionEvent;
use FOS\ElasticaBundle\Event\PostElasticaRequestEvent;
use FOS\ElasticaBundle\Event\PreElasticaRequestEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Times a search: the Elasticsearch requests it sends, what Elasticsearch reports of them
 * ("took", "profile") and the whole duration, the hits loaded and checked included.
 *
 * The paginated finders keep the Elasticsearch response to themselves: it is read from the
 * events of the FOS Elastica client.
 */
final class EsRequestRecorder implements ResetInterface
{
    /**
     * @var list<array{roundTrip: float, took: ?int, profile: array<string, mixed>|null}>|null null when not recording
     */
    private ?array $records = null;

    private ?int $requestStart = null;

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return array{0: T, 1: SearchTimings}
     */
    public function record(\Closure $run): array
    {
        $outer = $this->records;
        $this->records = [];
        $start = hrtime(true);
        try {
            $value = $run();
            $records = $this->records;
        } finally {
            $this->records = null !== $outer ? [...$outer, ...$this->records] : null;
        }
        $search = (hrtime(true) - $start) / 1_000_000;

        $took = null;
        $profile = null;
        foreach ($records as $record) {
            if (null !== $record['took']) {
                $took = ($took ?? 0) + $record['took'];
            }
            if (null !== $record['profile']) {
                $profile ??= ['shards' => []];
                $profile['shards'] = [...$profile['shards'], ...($record['profile']['shards'] ?? [])];
            }
        }

        return [$value, new SearchTimings(
            search: $search,
            es: array_sum(array_column($records, 'roundTrip')),
            took: $took,
            profile: $profile,
        )];
    }

    #[AsEventListener]
    public function onPreRequest(PreElasticaRequestEvent $event): void
    {
        if (null !== $this->records) {
            $this->requestStart = hrtime(true);
        }
    }

    #[AsEventListener]
    public function onPostRequest(PostElasticaRequestEvent $event): void
    {
        if (null === $roundTrip = $this->stop()) {
            return;
        }

        $data = $event->getResponse()->getData();
        $this->records[] = [
            'roundTrip' => $roundTrip,
            'took' => \is_int($data['took'] ?? null) ? $data['took'] : null,
            'profile' => \is_array($data['profile'] ?? null) ? $data['profile'] : null,
        ];
    }

    #[AsEventListener]
    public function onRequestException(ElasticaRequestExceptionEvent $event): void
    {
        if (null === $roundTrip = $this->stop()) {
            return;
        }

        $this->records[] = ['roundTrip' => $roundTrip, 'took' => null, 'profile' => null];
    }

    public function reset(): void
    {
        $this->records = null;
        $this->requestStart = null;
    }

    private function stop(): ?float
    {
        if (null === $this->records || null === $this->requestStart) {
            return null;
        }

        $roundTrip = (hrtime(true) - $this->requestStart) / 1_000_000;
        $this->requestStart = null;

        return $roundTrip;
    }
}
