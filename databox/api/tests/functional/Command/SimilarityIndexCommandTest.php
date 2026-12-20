<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Consumer\Handler\Similarity\SimilarityEmbed;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Service\Storage\RenditionManager;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use App\Tests\Functional\Similarity\EmbedderClientMock;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SimilarityIndexCommandTest extends AbstractDataboxTestCase
{
    /**
     * @var array<string, Asset>
     */
    private array $assets;

    protected function setUp(): void
    {
        parent::setUp();

        $workspace = $this->createWorkspace();
        $integration = new WorkspaceIntegration();
        $integration->setWorkspace($workspace);
        $integration->setIntegration(SimilarityIntegration::getName());
        $integration->setOwnerId('custom_owner');
        $integration->setPublic(false);
        $integration->setConfig([
            'rendition' => self::getService(RenditionManager::class)->getRenditionDefinitionByName($workspace->getId(), 'Preview')->getId(),
        ]);
        self::getEntityManager()->persist($integration);
        $this->assets = [
            'current' => $this->createEmbeddedAsset($workspace, EmbedderClientMock::MODEL),
            'former' => $this->createEmbeddedAsset($workspace, 'former'),
            'none' => $this->createEmbeddedAsset($workspace, null),
        ];
    }

    public function testEveryAssetIsQueued(): void
    {
        $this->assertEqualsCanonicalizing([
            [$this->assets['current']->getId(), false],
            [$this->assets['former']->getId(), false],
            [$this->assets['none']->getId(), false],
        ], $this->getQueued());
    }

    public function testForceIsKeptByTheMessages(): void
    {
        $this->assertEqualsCanonicalizing([
            [$this->assets['current']->getId(), true],
            [$this->assets['former']->getId(), true],
            [$this->assets['none']->getId(), true],
        ], $this->getQueued(['--force' => true]));
    }

    public function testOutdatedOnlyQueuesTheEmbeddingsOfAnotherModel(): void
    {
        $this->assertSame([[$this->assets['former']->getId(), true]], $this->getQueued(['--outdated' => true]));
    }

    public function testOutdatedRefusesAModelTheIndexDoesNotAccept(): void
    {
        self::getService(EmbedderClientMock::class)->setModel('large', 768);

        $tester = $this->runIndexCommand(['--outdated' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('The model "large" of the embedder computes vectors of 768 dimensions', $tester->getDisplay());
    }

    public function testForceAndOutdatedAreExclusive(): void
    {
        $this->assertSame(Command::INVALID, $this->runIndexCommand(['--force' => true, '--outdated' => true])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array{string, bool}> the asset ID and the "force" flag of each message
     */
    private function getQueued(array $input = []): array
    {
        $transport = InterceptedTransports::intercept(self::getContainer(), 'heavy');
        $tester = $this->runIndexCommand($input);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $queued = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SimilarityEmbed) {
                $queued[] = [$message->getAssetId(), $message->isForce()];
            }
        }

        return $queued;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runIndexCommand(array $input): CommandTester
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('app:similarity:index'));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private function createEmbeddedAsset(Workspace $workspace, ?string $model): Asset
    {
        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        if (null !== $model) {
            $embedding = new AssetEmbedding();
            $embedding->setAsset($asset);
            $embedding->setVector([1.0]);
            $embedding->setModel($model);
            self::getEntityManager()->persist($embedding);
        }
        self::getEntityManager()->flush();

        return $asset;
    }
}
