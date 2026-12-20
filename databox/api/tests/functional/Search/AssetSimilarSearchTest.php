<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MessengerBundle\Listener\TerminateStackListener;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use App\Attribute\Type\GeoPointAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowHelper;
use App\Service\Storage\RenditionManager;
use App\Service\Vector\AssetEmbeddingManager;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\AbstractSearchTestCase;

/**
 * `@similar = "<asset id>"` ranks the assets having an embedding by their
 * similarity to the given asset.
 */
class AssetSimilarSearchTest extends AbstractSearchTestCase
{
    use EmbeddedAssetTrait;

    public function testSimilarCondition(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $create = fn (string $name, ?array $vector): Asset => $this->createEmbeddedAsset($workspace, $name, $vector);
        $reference = $create('Reference', self::vector([0 => 1.0]));
        $close = $create('Close', self::vector([0 => 1.0, 1 => 0.2]));
        $far = $create('Far', self::vector([1 => 1.0]));
        $notEmbedded = $create('Not embedded', null);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $this->assertSame(['Close', 'Far'], $this->search(sprintf('@similar = "%s"', $reference->getId())));
        $this->assertSame([], $this->search(sprintf('@similar = "%s"', $notEmbedded->getId())));

        // The score of the kNN search of a cosine field: (1 + cosine) / 2
        $scores = $this->searchScores(sprintf('@similar = "%s"', $reference->getId()));
        $this->assertEqualsCanonicalizing([$close->getId(), $far->getId()], array_keys($scores));
        $this->assertEqualsWithDelta((1 + 1 / sqrt(1.04)) / 2, $scores[$close->getId()], 0.0001);
        $this->assertEqualsWithDelta(0.5, $scores[$far->getId()], 0.0001);

        $this->assertNull($this->searchScores(sprintf('NOT (@similar = "%s")', $reference->getId())));
        $this->assertNull($this->searchScores('@workspace = "'.$workspace->getId().'"'));
    }

    /**
     * The vectors of two models cannot be compared: neither ranked nor scored.
     */
    public function testAssetsEmbeddedByAnotherModelAreIgnored(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $reference = $this->createEmbeddedAsset($workspace, 'Reference', self::vector([0 => 1.0]));
        $same = $this->createEmbeddedAsset($workspace, 'Same model', self::vector([0 => 1.0, 1 => 1.0]));
        $this->createEmbeddedAsset($workspace, 'Other model', self::vector([0 => 1.0]), model: 'other');
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $condition = sprintf('@similar = "%s"', $reference->getId());
        $this->assertSame(['Same model'], $this->search($condition));
        $this->assertSame([$same->getId()], array_keys($this->searchScores($condition)));
    }

    /**
     * The nearest neighbors are looked for among the assets matching the other filters, not
     * filtered afterwards.
     */
    public function testOtherFiltersApplyToTheNearestNeighbors(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $collection = $this->createCollection(['workspace' => $workspace, 'public' => true]);
        $reference = $this->createEmbeddedAsset($workspace, 'Reference', self::vector([0 => 1.0]));
        $near = $this->createEmbeddedAsset($workspace, 'Near', self::vector([0 => 1.0, 1 => 0.1]));
        $this->createEmbeddedAsset($workspace, 'Far', self::vector([0 => 1.0, 1 => 2.0]), ['collectionId' => $collection->getId()]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        self::indexCopies($near, 600);

        $this->assertSame(['Far'], $this->search(sprintf('@similar = "%s"', $reference->getId()), ['parents' => [$collection->getId()]]));
    }

    public function testSimilarConditionOnAnAggregationOnlySearch(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $location = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Location',
            'slug' => 'location',
            'type' => GeoPointAttributeType::NAME,
            'no_flush' => true,
        ]);
        $create = fn (string $name, array $vector): Asset => $this->createEmbeddedAsset($workspace, $name, $vector, [
            'attributes' => [['definition' => $location, 'value' => '48.8566,2.3522']],
        ]);
        $reference = $create('Reference', self::vector([0 => 1.0]));
        $create('Close', self::vector([0 => 1.0, 1 => 0.2]));
        $create('Far', self::vector([1 => 1.0]));
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $response = self::createClient()->request('GET', '/assets/geo-clusters', [
            'query' => [
                'field' => 'location_geo-point_s',
                'conditions' => [sprintf('@similar = "%s"', $reference->getId())],
            ],
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $this->assertSame(2, $response->toArray()['geolocated']);
    }

    /**
     * `/assets/{id}/similar` only ranks the assets the user may find: the attribute filter
     * rules apply to the nearest neighbors, and the scores only cover the returned assets.
     */
    public function testSimilarEndpointAppliesAttributeFilterRules(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        // The reference itself must be readable by the user the rule targets
        $reference = $this->createEmbeddedAsset($workspace, 'Reference', self::vector([0 => 1.0]), ['tags' => ['shown']]);
        $visible = $this->createEmbeddedAsset($workspace, 'Visible', self::vector([0 => 1.0, 1 => 0.5]), ['tags' => ['shown']]);
        $this->createEmbeddedAsset($workspace, 'Hidden', self::vector([0 => 1.0, 1 => 0.2]));
        self::getAttributeFilterManager()->saveRule(
            $workspace,
            [KeycloakClientTestMock::USER_UID],
            [],
            sprintf('tags = "%s"', $this->findOrCreateTagEntity('shown', $workspace)->getId()),
        );
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $similar = function (string $userId) use ($reference): array {
            $response = self::createClient()->request('GET', '/assets/'.$reference->getId().'/similar', [
                'headers' => [
                    'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
                ],
            ]);

            return $this->getDataFromResponse($response, 200);
        };

        $data = $similar(KeycloakClientTestMock::USER_UID);
        $this->assertSame(['Visible'], array_map(fn (array $asset): ?string => $asset['name'] ?? null, $data['member']));
        $this->assertSame([$visible->getId()], array_keys($data['scores']));

        // The rule only targets USER_UID
        $data = $similar(KeycloakClientTestMock::OTHER_USER_UID);
        $this->assertSame(['Hidden', 'Visible'], array_map(fn (array $asset): ?string => $asset['name'] ?? null, $data['member']));
    }

    /**
     * The embedding job runs once the asset is already indexed (and again on a workflow rerun):
     * the document must follow.
     */
    public function testEmbeddingComputedAfterIndexationIsIndexed(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $reference = $this->createEmbeddedAsset($workspace, 'Reference', self::vector([0 => 1.0]));
        $late = $this->createEmbeddedAsset($workspace, 'Late', null);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        $this->assertSame([], $this->search(sprintf('@similar = "%s"', $reference->getId())));

        $em = self::getEntityManager();
        $embedding = new AssetEmbedding();
        $embedding->setAsset($late);
        $embedding->setVector(self::vector([0 => 1.0, 1 => 0.5]));
        $embedding->setModel('test');
        $em->persist($embedding);
        $em->flush();
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        $this->assertSame(['Late'], $this->search(sprintf('@similar = "%s"', $reference->getId())));

        // Rerun: the vector changes in place
        $em = self::getEntityManager();
        $embedding = $em->getRepository(AssetEmbedding::class)->findOneBy(['asset' => $late->getId()]);
        $embedding->setVector(self::vector([1 => 1.0]));
        $em->flush();
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        $this->assertSame(self::vector([1 => 1.0]), $this->getIndexedEmbedding($late));
    }

    /**
     * Workflow jobs run in a transaction defer their callbacks to the terminate stack, and in
     * dev (sync transports) the embedding is persisted from there: it must still be indexed,
     * including when a callback adds another one.
     */
    public function testEmbeddingPersistedFromTheTerminateStackIsIndexed(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $first = $this->createEmbeddedAsset($workspace, 'First', null);
        $second = $this->createEmbeddedAsset($workspace, 'Second', null);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        $this->assertNull($this->getIndexedEmbedding($first));
        $this->assertNull($this->getIndexedEmbedding($second));

        /** @var TerminateStackListener $terminateStack */
        $terminateStack = self::getService(TerminateStackListener::class);
        $terminateStack->addCallback(function () use ($terminateStack, $first, $second): void {
            $this->persistEmbedding($first, self::vector([0 => 1.0]));
            $terminateStack->addCallback(function () use ($second): void {
                $this->persistEmbedding($second, self::vector([1 => 1.0]));
            });
        });
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $this->assertSame(self::vector([0 => 1.0]), $this->getIndexedEmbedding($first));
        $this->assertSame(self::vector([1 => 1.0]), $this->getIndexedEmbedding($second));
    }

    /**
     * A rolled back transaction only discards the indexation scheduled while it was open,
     * not what earlier committed transactions scheduled.
     */
    public function testRollbackOfAnotherTransactionKeepsTheScheduledIndexation(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $kept = $this->createEmbeddedAsset($workspace, 'Kept', null);
        $discarded = $this->createEmbeddedAsset($workspace, 'Discarded', null);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $this->persistEmbedding($kept, self::vector([0 => 1.0]));

        $em = self::getEntityManager();
        $connection = $em->getConnection();
        $connection->beginTransaction();
        $this->persistEmbedding($discarded, self::vector([1 => 1.0]));
        $connection->rollBack();
        // The rolled back embedding is still managed
        $em->clear();

        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $this->assertSame(self::vector([0 => 1.0]), $this->getIndexedEmbedding($kept));
        $this->assertNull($this->getIndexedEmbedding($discarded));
    }

    /**
     * A rerun of the similarity job from the run screen computes the embedding (from the
     * thumbnail of a document) and the asset document follows.
     */
    public function testRerunOfTheSimilarityJobIndexesTheEmbedding(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'ownerId' => KeycloakClientTestMock::USER_UID,
        ]);
        /** @var RenditionManager $renditionManager */
        $renditionManager = self::getService(RenditionManager::class);
        $em = self::getEntityManager();
        $similarity = new WorkspaceIntegration();
        $similarity->setWorkspace($workspace);
        $similarity->setIntegration(SimilarityIntegration::getName());
        $similarity->setOwnerId(KeycloakClientTestMock::USER_UID);
        $similarity->setPublic(false);
        $similarity->setConfig(['rendition' => $renditionManager->getRenditionDefinitionByName($workspace->getId(), 'Preview')->getId()]);
        $em->persist($similarity);

        $document = $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Document',
            'public' => true,
            'ownerId' => KeycloakClientTestMock::USER_UID,
            'no_flush' => true,
        ]);
        $source = $this->createLocalFile($workspace, 'application/pdf', '/not/fetched.pdf');
        $document->setSource($source);
        foreach (['Main' => $source, 'Preview' => $source, 'Thumbnail' => $this->createLocalFile($workspace, 'image/png', __DIR__.'/../../fixtures/files/alchemy.png')] as $name => $file) {
            $rendition = new AssetRendition();
            $rendition->setAsset($document);
            $rendition->setDefinition($renditionManager->getRenditionDefinitionByName($workspace->getId(), $name));
            $rendition->setFile($file);
            $em->persist($rendition);
        }
        $em->flush();
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        $this->assertNull($this->getIndexedEmbedding($document));

        /** @var StateRepositoryInterface $stateRepository */
        $stateRepository = self::getContainer()->get(StateRepositoryInterface::class);
        $state = new ModelWorkflowState(
            $stateRepository,
            'asset-ingest:'.$workspace->getId(),
            AssetIngestWorkflowEvent::createEvent($document),
        );
        $stateRepository->persistWorkflowState($state);
        $jobId = WorkflowHelper::getJobIdPrefix(self::getService(IntegrationManager::class)->getIntegrationConfiguration($similarity));
        $stateRepository->persistJobState(new JobState($state->getId(), $jobId, JobState::STATUS_SKIPPED));

        $client = static::createClient();
        $client->request('POST', '/workflows/'.$state->getId().'/jobs/'.$jobId.'/rerun', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);
        $this->assertResponseIsSuccessful();
        self::waitForESIndex('asset');

        $this->assertNotNull(self::getService(AssetEmbeddingManager::class)->getAssetEmbedding($document), 'Embedding computed');
        $this->assertNotNull($this->getIndexedEmbedding($document), 'Embedding indexed');
    }

    private function createLocalFile(Workspace $workspace, string $type, string $path): File
    {
        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPathPublic(true);
        $file->setPath('test/'.uniqid());
        $file->setType($type);
        // Short-circuits the storage fetch
        $file->localTmpPath = $path;
        self::getEntityManager()->persist($file);

        return $file;
    }

    /**
     * @return float[]|null
     */
    private function getIndexedEmbedding(Asset $asset): ?array
    {
        return self::$documentIndices['asset']->getDocument($asset->getId())->getData()['embedding'] ?? null;
    }

    /**
     * @param float[] $vector
     */
    private function persistEmbedding(Asset $asset, array $vector): void
    {
        $em = self::getEntityManager();
        $embedding = new AssetEmbedding();
        $embedding->setAsset($asset);
        $embedding->setVector($vector);
        $embedding->setModel('test');
        $em->persist($embedding);
        $em->flush();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string[] names of the results, in their order
     */
    private function search(string $condition, array $query = []): array
    {
        $response = self::createClient()->request('GET', '/assets', [
            'query' => [...$query, 'conditions' => [$condition]],
        ]);
        $data = $this->getDataFromResponse($response, 200)['member'];

        return array_map(fn (array $asset): ?string => $asset['name'] ?? null, $data);
    }

    /**
     * @return array<string, float>|null similarity scores of the results, by asset ID
     */
    private function searchScores(string $condition): ?array
    {
        $response = self::createClient()->request('GET', '/assets', [
            'query' => ['conditions' => [$condition]],
        ]);

        return $this->getDataFromResponse($response, 200)['scores'] ?? null;
    }
}
