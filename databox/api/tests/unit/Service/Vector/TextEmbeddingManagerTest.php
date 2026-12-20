<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Vector;

use Alchemy\CoreBundle\Listener\ClientExceptionListener;
use App\Entity\Core\AssetEmbedding;
use App\Exception\SimilarityEmbedderUnavailableException;
use App\Service\Fixture\FixtureAnalysisCache;
use App\Service\Vector\EmbedderClient;
use App\Service\Vector\TextEmbeddingManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class TextEmbeddingManagerTest extends TestCase
{
    private string $model = 'clip';
    private string $healthModel = 'clip';
    private int $dim = AssetEmbedding::DIMS;

    /**
     * @var string[]
     */
    private array $embedded = [];

    public function testThePhraseIsEmbeddedOncePerModel(): void
    {
        $manager = $this->createManager(new ArrayAdapter());

        $vector = $manager->getTextVector("  a\tblue   helmet ");
        $this->assertSame('clip', $vector->model);
        $this->assertCount(AssetEmbedding::DIMS, $vector->vector);
        $this->assertEquals($vector, $manager->getTextVector('a blue helmet'));
        // "é" as one or two code points
        $manager->getTextVector("caf\u{E9}");
        $manager->getTextVector("cafe\u{301}");

        $this->assertSame(['a blue helmet', "caf\u{E9}"], $this->embedded);
    }

    /**
     * The model of the embedder is cached: the first phrase embedded by a new one reveals it.
     */
    public function testAChangeOfModelIsFollowed(): void
    {
        $manager = $this->createManager(new ArrayAdapter());
        $manager->getTextVector('a helmet');

        $this->model = $this->healthModel = 'multilingual';
        $this->assertSame('clip', $manager->getTextVector('a helmet')->model);
        $this->assertSame('multilingual', $manager->getTextVector('the rain')->model);
        $this->assertSame('multilingual', $manager->getTextVector('a helmet')->model);
        $manager->getTextVector('a helmet');

        $this->assertSame(['a helmet', 'the rain', 'a helmet'], $this->embedded);
    }

    #[DataProvider('getFailures')]
    public function testAnUnavailableEmbedder(MockResponse $response): void
    {
        $embedder = new EmbedderClient(new MockHttpClient($response, 'http://embedder'), new ClientExceptionListener(), new FixtureAnalysisCache(false, sys_get_temp_dir()));
        $manager = new TextEmbeddingManager($embedder, new ArrayAdapter(), new NullLogger());

        try {
            $manager->getTextVector('a helmet');
            $this->fail('No exception');
        } catch (SimilarityEmbedderUnavailableException $e) {
            $this->assertSame(503, $e->getStatusCode());
            $this->assertStringNotContainsString('http', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{MockResponse}>
     */
    public static function getFailures(): array
    {
        return [
            'unreachable' => [new MockResponse('', ['error' => 'Could not resolve host'])],
            'overloaded' => [new MockResponse('{"detail":"Too many requests"}', ['http_code' => 503])],
            'refused' => [new MockResponse('{"detail":"Unauthorized"}', ['http_code' => 401])],
        ];
    }

    public function testVectorsTheIndexCannotCompareAreRefused(): void
    {
        $this->dim = 768;
        $manager = $this->createManager(new ArrayAdapter());

        $this->expectException(SimilarityEmbedderUnavailableException::class);
        $manager->getTextVector('a helmet');
    }

    private function createManager(ArrayAdapter $cache): TextEmbeddingManager
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            if (str_ends_with($url, '/healthz')) {
                return new JsonMockResponse(['status' => 'ok', 'model' => $this->healthModel, 'dim' => $this->dim]);
            }

            $this->embedded[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['text'];

            return new JsonMockResponse(['vector' => array_fill(0, $this->dim, 0.5), 'model' => $this->model, 'dim' => $this->dim]);
        }, 'http://embedder');

        return new TextEmbeddingManager(
            new EmbedderClient($client, new ClientExceptionListener(), new FixtureAnalysisCache(false, sys_get_temp_dir())),
            $cache,
            new NullLogger(),
        );
    }
}
