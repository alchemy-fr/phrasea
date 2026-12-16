<?php

declare(strict_types=1);

namespace App\Tests\Unit\ElasticSearch;

use App\Elasticsearch\EsRequestRecorder;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastica\Response;
use FOS\ElasticaBundle\Event\ElasticaRequestExceptionEvent;
use FOS\ElasticaBundle\Event\PostElasticaRequestEvent;
use FOS\ElasticaBundle\Event\PreElasticaRequestEvent;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

class EsRequestRecorderTest extends TestCase
{
    private EsRequestRecorder $recorder;

    protected function setUp(): void
    {
        $this->recorder = new EsRequestRecorder();
    }

    public function testTheRequestsSentWhileRecordingAreTimed(): void
    {
        [$value, $timings] = $this->recorder->record(function (): string {
            $this->sendRequest('{"took": 3, "profile": {"shards": [{"id": "hits"}]}}', 20_000);
            $this->sendRequest('{"took": 4}');
            $this->sendRequest('{"took": 5, "profile": {"shards": [{"id": "facets"}]}}');
            $this->recorder->onPreRequest(new PreElasticaRequestEvent('asset/_search', 'POST', [], []));
            $this->recorder->onRequestException(new ElasticaRequestExceptionEvent(new Request('POST', 'http://es/asset/_search'), new ServerResponseException('timeout')));
            usleep(10_000);

            return 'result';
        });

        $this->assertSame('result', $value);
        $this->assertSame(12, $timings->took);
        $this->assertSame(['shards' => [['id' => 'hits'], ['id' => 'facets']]], $timings->profile);
        $this->assertGreaterThanOrEqual(20.0, $timings->es);
        $this->assertGreaterThanOrEqual($timings->es + 10.0, $timings->search);
    }

    public function testTheRequestsSentOutsideARecordingAreIgnored(): void
    {
        $this->sendRequest('{"took": 50}');

        [, $timings] = $this->recorder->record(fn (): null => null);

        $this->assertNull($timings->took);
        $this->assertNull($timings->profile);
        $this->assertSame(0.0, $timings->es);
    }

    public function testANestedRecordingAlsoCountsInTheOuterOne(): void
    {
        [[, $inner], $outer] = $this->recorder->record(function (): array {
            $this->sendRequest('{"took": 2}');

            return $this->recorder->record(function (): null {
                $this->sendRequest('{"took": 5}');

                return null;
            });
        });

        $this->assertSame(5, $inner->took);
        $this->assertSame(7, $outer->took);
    }

    private function sendRequest(string $response, int $sleepUs = 0): void
    {
        $this->recorder->onPreRequest(new PreElasticaRequestEvent('asset/_search', 'POST', [], []));
        usleep($sleepUs);
        $this->recorder->onPostRequest(new PostElasticaRequestEvent(new Request('POST', 'http://es/asset/_search'), new Response($response, 200)));
    }
}
