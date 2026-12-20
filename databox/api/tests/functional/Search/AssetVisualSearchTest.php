<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Asset;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Service\Storage\RenditionManager;
use App\Tests\Functional\AbstractSearchTestCase;
use App\Tests\Functional\Similarity\EmbedderClientMock;
use Elastica\Document;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * `@visual = "<phrase>"` ranks the assets by the similarity of their image to the phrase.
 */
class AssetVisualSearchTest extends AbstractSearchTestCase
{
    use EmbeddedAssetTrait;

    private const string HELMET = '@visual = "a helmet"';

    public function testRanksTheAssetsAboveTheThreshold(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        $this->createImage($workspace, 'Not embedded', null);
        $this->createImage($workspace, 'Unrelated', self::vector([1 => 1.0]));
        $this->createImage($workspace, 'Below the threshold', self::vector([0 => 0.1, 1 => 1.0]));
        $this->createImage($workspace, 'Far', self::vector([0 => 0.4, 1 => 1.0]));
        $this->createImage($workspace, 'Close', self::vector([0 => 1.0, 1 => 0.3]));
        $this->index();

        $this->assertSame(['Close', 'Far'], $this->searchNames([self::HELMET]));
        $this->assertSame(['Unrelated', 'Below the threshold', 'Far', 'Close'], $this->searchNames(['@visual = "the rain"']));
        // The spaces are not significant
        $this->assertSame(['Close', 'Far'], $this->searchNames(['@visual = "  a   helmet "']));

        // The scale of @similar does not apply to a phrase
        $this->assertNull($this->getDataFromResponse($this->search([self::HELMET]), 200)['scores'] ?? null);
    }

    public function testInvertedCondition(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        $this->createImage($workspace, 'Unrelated', self::vector([1 => 1.0]));
        $this->createImage($workspace, 'Close', self::vector([0 => 1.0, 1 => 0.2]));
        $this->index();

        $this->assertSame(['Unrelated'], $this->searchNames([sprintf('NOT (%s)', self::HELMET)]));
    }

    public function testAConditionCombinedWithAndOrOrIsRefused(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        $this->createImage($workspace, 'Unrelated', self::vector([1 => 1.0]));
        $this->createImage($workspace, 'Close', self::vector([0 => 1.0, 1 => 0.2]));
        $this->index();

        foreach ([
            sprintf('%s AND @isStory = false', self::HELMET),
            sprintf('@isStory = false AND %s', self::HELMET),
            sprintf('%s OR @isStory = true', self::HELMET),
            sprintf('NOT (%s AND @isStory = false)', self::HELMET),
            sprintf('@isStory = false AND NOT (%s)', self::HELMET),
        ] as $condition) {
            $response = $this->search([$condition]);
            $this->assertSame(400, $response->getStatusCode(), $condition);
            $this->assertSame('@visual cannot be combined with AND or OR: give the other criteria as separate conditions', $response->toArray(false)['detail'] ?? null, $condition);
        }

        // In parentheses, it is still alone: ranked as such
        $this->assertSame(['Close'], $this->searchNames([sprintf('(%s)', self::HELMET)]));
        $this->assertSame(['Close'], $this->searchNames([self::HELMET, '@isStory = false']));
    }

    public function testOnlyTheAssetsTheUserMayFindAreRanked(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        $this->createImage($workspace, 'Visible', self::vector([0 => 1.0, 1 => 0.5]), ['tags' => ['shown']]);
        $this->createImage($workspace, 'Hidden by the rule', self::vector([0 => 1.0]));
        $private = $this->createImage($workspace, 'Private', self::vector([0 => 1.0, 1 => 0.1]), ['tags' => ['shown']]);
        $private->setPrivacy(Asset::SECRET);
        self::getEntityManager()->flush();
        self::getAttributeFilterManager()->saveRule(
            $workspace,
            [KeycloakClientTestMock::USER_UID],
            [],
            sprintf('tags = "%s"', $this->findOrCreateTagEntity('shown', $workspace)->getId()),
        );
        $this->index();

        $this->assertSame(['Visible'], $this->searchNames([self::HELMET], userId: KeycloakClientTestMock::USER_UID));
        // The rule only targets USER_UID
        $this->assertSame(['Hidden by the rule', 'Visible'], $this->searchNames([self::HELMET], userId: KeycloakClientTestMock::OTHER_USER_UID));
    }

    /**
     * The nearest images of the index may all be out of the collection: they must not take the
     * place of the ones of the collection.
     */
    public function testACollectionOnlyHavingFarNeighbors(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        $collection = $this->createCollection(['workspace' => $workspace, 'public' => true]);
        $near = $this->createImage($workspace, 'Near', self::vector([0 => 1.0, 1 => 0.1]));
        $this->createImage($workspace, 'Far', self::vector([0 => 1.0, 1 => 2.0]), ['collectionId' => $collection->getId()]);
        $this->createImage($workspace, 'Farther', self::vector([0 => 1.0, 1 => 3.0]), ['collectionId' => $collection->getId()]);
        $this->index();
        self::indexCopies($near, 600);

        $this->assertSame(['Far', 'Farther'], $this->searchNames([self::HELMET], ['parents' => [$collection->getId()]]));
        $this->assertSame(['Far', 'Farther'], $this->searchNames([self::HELMET, sprintf('@collection = "%s"', $collection->getId())]));
    }

    public function testOnlyTheVectorsOfTheModelOfTheEmbedderAreCompared(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        $this->createImage($workspace, 'Same model', self::vector([0 => 1.0, 1 => 1.0]));
        $this->createEmbeddedAsset($workspace, 'Former model', self::vector([0 => 1.0]), model: 'former');
        $notReindexed = $this->createEmbeddedAsset($workspace, 'Not reindexed', self::vector([0 => 1.0, 1 => 0.1]), model: 'former');
        $this->index();
        $this->assertSame(['Same model'], $this->searchNames([self::HELMET]));

        // A document indexed before its model was
        $index = self::$documentIndices['asset'];
        $data = $index->getDocument($notReindexed->getId())->getData();
        $this->assertSame('former', $data['embeddingModel']);
        unset($data['embeddingModel']);
        $index->addDocument(new Document($notReindexed->getId(), $data));
        $index->refresh();

        $this->assertSame(['Not reindexed', 'Same model'], $this->searchNames([self::HELMET]));
    }

    public function testInvalidConditionsAreRefused(): void
    {
        $this->createSimilarityWorkspace();
        self::getEntityManager()->flush();

        foreach ([
            '@visual != "a helmet"' => 'Operator "!=" is not supported for @visual field',
            '@visual CONTAINS "a helmet"' => 'Operator "CONTAINS" is not supported for @visual field',
            '@visual = "  "' => '@visual expects a phrase',
            sprintf('@visual = "%s"', str_repeat('é', 501)) => 'The phrase of @visual is limited to 500 characters',
        ] as $condition => $detail) {
            $response = $this->search([$condition]);
            $this->assertSame(400, $response->getStatusCode(), $condition);
            $this->assertSame($detail, $response->toArray(false)['detail'] ?? null);
        }

        $this->assertSame(400, $this->search([self::HELMET], ['order' => ['@visual' => 'asc']])->getStatusCode());
    }

    public function testDoesNotExistWithoutAnEnabledSimilarityIntegration(): void
    {
        $workspace = $this->createSimilarityWorkspace();
        self::getEntityManager()->flush();
        $this->assertContains('@visual', $this->getBuiltInAttributeIds());

        $integration = self::getEntityManager()->getRepository(WorkspaceIntegration::class)->findOneBy([
            'workspace' => $workspace->getId(),
            'integration' => SimilarityIntegration::getName(),
        ]);
        $integration->setEnabled(false);
        self::getEntityManager()->flush();

        $this->assertNotContains('@visual', $this->getBuiltInAttributeIds());
        $response = $this->search([self::HELMET]);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Built-in field "@visual" not found', $response->toArray(false)['detail'] ?? null);
    }

    public function testEmbedderUnavailable(): void
    {
        $this->createSimilarityWorkspace();
        self::getEntityManager()->flush();

        foreach (['application/ld+json', 'application/json'] as $format) {
            $response = $this->search([sprintf('@visual = "%s"', EmbedderClientMock::UNAVAILABLE_TEXT)], accept: $format);

            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame(['5'], $response->getHeaders(false)['retry-after'] ?? null);
            $data = json_decode($response->getContent(false), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('The search in the images is temporarily unavailable, try again in a moment.', $data['detail'] ?? null);
            $this->assertSame(503, $data['status'] ?? null);
            $this->assertStringNotContainsString('similarity-embedder', $data['detail']);
        }
    }

    private function createSimilarityWorkspace(): Workspace
    {
        $workspace = $this->createWorkspace([
            'public' => true,
        ]);
        $integration = new WorkspaceIntegration();
        $integration->setWorkspace($workspace);
        $integration->setIntegration(SimilarityIntegration::getName());
        $integration->setOwnerId(KeycloakClientTestMock::USER_UID);
        $integration->setPublic(false);
        $integration->setConfig([
            'rendition' => self::getService(RenditionManager::class)->getRenditionDefinitionByName($workspace->getId(), 'Preview')->getId(),
        ]);
        self::getEntityManager()->persist($integration);

        return $workspace;
    }

    /**
     * @param float[]|null         $vector
     * @param array<string, mixed> $options
     */
    private function createImage(Workspace $workspace, string $name, ?array $vector, array $options = []): Asset
    {
        return $this->createEmbeddedAsset($workspace, $name, $vector, $options, EmbedderClientMock::MODEL);
    }

    private function index(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
    }

    /**
     * @param string[]             $conditions
     * @param array<string, mixed> $query
     */
    private function search(array $conditions, array $query = [], ?string $userId = null, string $accept = 'application/ld+json'): ResponseInterface
    {
        $headers = ['Accept' => $accept];
        if (null !== $userId) {
            $headers['Authorization'] = 'Bearer '.KeycloakClientTestMock::getJwtFor($userId);
        }

        return self::createClient()->request('GET', '/assets', [
            'query' => [...$query, 'conditions' => $conditions],
            'headers' => $headers,
        ]);
    }

    /**
     * @param string[]             $conditions
     * @param array<string, mixed> $query
     *
     * @return string[] names of the results, in their order
     */
    private function searchNames(array $conditions, array $query = [], ?string $userId = null): array
    {
        return array_column($this->getDataFromResponse($this->search($conditions, $query, $userId), 200)['member'], 'name');
    }

    /**
     * @return string[]
     */
    private function getBuiltInAttributeIds(): array
    {
        $response = self::createClient()->request('GET', '/built-in-attributes');

        return array_column($this->getDataFromResponse($response, 200)['member'], 'id');
    }
}
