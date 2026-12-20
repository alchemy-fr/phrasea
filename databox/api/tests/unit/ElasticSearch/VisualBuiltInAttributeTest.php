<?php

declare(strict_types=1);

namespace App\Tests\Unit\ElasticSearch;

use App\Elasticsearch\AQL\ConditionOperatorEnum;
use App\Elasticsearch\BuiltInAttribute\VisualBuiltInAttribute;
use App\Elasticsearch\Query\Knn;
use App\Elasticsearch\SimilarAssetSearch;
use App\Entity\Integration\WorkspaceIntegration;
use App\Service\Vector\TextEmbeddingManager;
use App\Service\Vector\TextVector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Elastica\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class VisualBuiltInAttributeTest extends TestCase
{
    public function testCreateFilterQuery(): void
    {
        $filters = [new Query\Term(['workspaceId' => 'w1'])];
        $textEmbeddingManager = $this->createMock(TextEmbeddingManager::class);
        $textEmbeddingManager->expects($this->once())
            ->method('getTextVector')
            ->with('a helmet')
            ->willReturn(new TextVector([0.1, 0.2], 'clip'));
        $similarAssetSearch = $this->createMock(SimilarAssetSearch::class);
        $similarAssetSearch->expects($this->once())
            ->method('createVectorKnnQuery')
            ->with('user-1', ['group-1'], [0.1, 0.2], 'clip', 500, $filters)
            ->willReturn(new Knn('embedding', [0.1, 0.2], 500));

        $attribute = new VisualBuiltInAttribute($this->createStub(EntityManagerInterface::class), $textEmbeddingManager, $similarAssetSearch, 0.25);
        $query = $attribute->createFilterQuery('a helmet', ConditionOperatorEnum::EQUALS, [
            'userId' => 'user-1',
            'groupIds' => ['group-1'],
            SimilarAssetSearch::OPT_SEARCH_FILTERS => $filters,
        ]);

        $this->assertSame(0.25, $query->toArray()['knn']['similarity']);
        $this->assertTrue($attribute->isScoreBasedQuery());
        $this->assertFalse($attribute->isFacet());
        $this->assertFalse($attribute->isSortable());
    }

    #[DataProvider('getInvalidCriteria')]
    public function testInvalidCriteriaAreRefusedWithoutCallingTheEmbedder(mixed $value, ConditionOperatorEnum $operator): void
    {
        $textEmbeddingManager = $this->createMock(TextEmbeddingManager::class);
        $textEmbeddingManager->expects($this->never())->method('getTextVector');
        $attribute = new VisualBuiltInAttribute(
            $this->createStub(EntityManagerInterface::class),
            $textEmbeddingManager,
            $this->createStub(SimilarAssetSearch::class),
            0.2,
        );

        $this->expectException(BadRequestHttpException::class);
        $attribute->createFilterQuery($value, $operator, []);
    }

    /**
     * @return array<string, array{mixed, ConditionOperatorEnum}>
     */
    public static function getInvalidCriteria(): array
    {
        return [
            'operator' => ['a helmet', ConditionOperatorEnum::NOT_EQUALS],
            'list' => [['a helmet'], ConditionOperatorEnum::EQUALS],
            'number' => [12, ConditionOperatorEnum::EQUALS],
            'null' => [null, ConditionOperatorEnum::EQUALS],
            'blank' => [" \t", ConditionOperatorEnum::EQUALS],
            'too long' => [str_repeat('é', 501), ConditionOperatorEnum::EQUALS],
        ];
    }

    public function testTheIntegrationsAreReadOncePerRequest(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->exactly(2))
            ->method('findOneBy')
            ->with(['integration' => 'core.similarity', 'enabled' => true])
            ->willReturnOnConsecutiveCalls(null, new WorkspaceIntegration());
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $attribute = new VisualBuiltInAttribute($em, $this->createStub(TextEmbeddingManager::class), $this->createStub(SimilarAssetSearch::class), 0.2);
        $this->assertFalse($attribute->isEnabled());
        $this->assertFalse($attribute->isEnabled());
        $attribute->reset();
        $this->assertTrue($attribute->isEnabled());
        $this->assertTrue($attribute->isEnabled());
    }
}
