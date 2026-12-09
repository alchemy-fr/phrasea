<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\UserSpace;

use App\Api\Processor\RecentSearchProcessor;
use App\Entity\SavedSearch\RecentSearch;
use App\Tests\Functional\AbstractDataboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecentSearchApiTest extends AbstractDataboxTestCase
{
    use UserSpaceTestTrait;

    private const array SEARCH = [
        'query' => 'cats',
        'conditions' => [['id' => 'c1', 'query' => 'color = "red"']],
        'sortBy' => [['a' => 'title', 'w' => 0, 'g' => false]],
    ];

    public function testRecord(): void
    {
        $data = $this->apiJson('POST', '/recent-searches', self::USER, self::SEARCH);

        $this->assertSame('recent-search', $data['@type']);
        $this->assertSame(self::SEARCH, $data['data']);
        $this->assertArrayHasKey('usedAt', $data);

        $recentSearch = self::getEntityManager()->find(RecentSearch::class, $data['id']);
        $this->assertSame(self::USER, $recentSearch->getOwnerId());
    }

    public function testTheSameSearchIsRecordedOnce(): void
    {
        $search = $this->createRecentSearch(self::SEARCH, self::USER, '-2 hours');
        $other = $this->createRecentSearch(['query' => 'dogs'], self::USER, '-1 hour');
        $this->assertSame([$other->getId(), $search->getId()], $this->memberIds($this->apiJson('GET', '/recent-searches')));

        // Other condition IDs and another sort: the same search, moved to the top with its new sort
        $sortBy = [['a' => 'createdAt', 'w' => 1, 'g' => false]];
        $data = $this->apiJson('POST', '/recent-searches', self::USER, [
            'query' => ' cats ',
            'conditions' => [['id' => 'other', 'query' => 'color = "red"']],
            'sortBy' => $sortBy,
        ]);
        $this->assertSame($search->getId(), $data['id']);
        $this->assertSame($sortBy, $data['data']['sortBy']);

        $list = $this->apiJson('GET', '/recent-searches');
        $this->assertSame([$search->getId(), $other->getId()], $this->memberIds($list));

        // An inverted or disabled condition makes another search
        $inversed = $this->apiJson('POST', '/recent-searches', self::USER, [
            'query' => 'cats',
            'conditions' => [['id' => 'c1', 'query' => 'color = "red"', 'inversed' => true]],
        ]);
        $this->assertNotSame($search->getId(), $inversed['id']);
        $this->assertCount(3, $this->members($this->apiJson('GET', '/recent-searches')));
    }

    public function testListIsLimitedToTheCurrentUser(): void
    {
        $mine = $this->createRecentSearch(self::SEARCH, self::USER, '-1 hour');
        $this->createRecentSearch(self::SEARCH, self::OTHER, '-1 hour');

        $this->assertSame([$mine->getId()], $this->memberIds($this->apiJson('GET', '/recent-searches')));
    }

    public function testListLimit(): void
    {
        $newest = $this->createRecentSearch(['query' => 'a'], self::USER, '-1 minute');
        $second = $this->createRecentSearch(['query' => 'b'], self::USER, '-2 minutes');
        $this->createRecentSearch(['query' => 'c'], self::USER, '-3 minutes');

        $this->assertSame(
            [$newest->getId(), $second->getId()],
            $this->memberIds($this->apiJson('GET', '/recent-searches', query: ['limit' => 2]))
        );
    }

    public function testHistoryIsPruned(): void
    {
        $max = RecentSearchProcessor::MAX_PER_USER;
        $oldest = $this->createRecentSearch(['query' => 'oldest'], self::USER, sprintf('-%d minutes', $max + 1));
        for ($i = $max - 1; $i > 0; --$i) {
            $this->createRecentSearch(['query' => 'q'.$i], self::USER, sprintf('-%d minutes', $i));
        }
        $otherUser = $this->createRecentSearch(['query' => 'oldest'], self::OTHER, '-1 year');

        $this->apiJson('POST', '/recent-searches', self::USER, ['query' => 'newest']);

        $em = self::getEntityManager();
        $em->clear();
        $this->assertCount($max, $em->getRepository(RecentSearch::class)->findBy(['ownerId' => self::USER]));
        $this->assertNull($em->find(RecentSearch::class, $oldest->getId()));
        $this->assertNotNull($em->find(RecentSearch::class, $otherUser->getId()));
    }

    public function testDelete(): void
    {
        $search = $this->createRecentSearch(self::SEARCH, self::USER, '-1 hour');
        $uri = '/recent-searches/'.$search->getId();

        $this->assertStatus(401, 'DELETE', $uri, null);
        $this->assertStatus(403, 'DELETE', $uri, self::OTHER);
        $this->assertStatus(204, 'DELETE', $uri, self::USER);
        $this->assertSame([], $this->memberIds($this->apiJson('GET', '/recent-searches')));
    }

    public function testClear(): void
    {
        $this->createRecentSearch(['query' => 'a'], self::USER, '-1 hour');
        $this->createRecentSearch(['query' => 'b'], self::USER, '-2 hours');
        $other = $this->createRecentSearch(['query' => 'a'], self::OTHER, '-1 hour');

        $this->assertStatus(204, 'POST', '/recent-searches/clear', self::USER, []);

        $this->assertSame([], $this->memberIds($this->apiJson('GET', '/recent-searches')));
        $this->assertSame([$other->getId()], $this->memberIds($this->apiJson('GET', '/recent-searches', self::OTHER)));
    }

    public function testAnonymousUsersHaveNoHistory(): void
    {
        $this->assertStatus(401, 'GET', '/recent-searches', null);
        $this->assertStatus(401, 'POST', '/recent-searches', null, self::SEARCH);
        $this->assertStatus(401, 'POST', '/recent-searches/clear', null, []);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('getInvalidSearches')]
    public function testValidation(array $payload): void
    {
        $this->assertStatus(422, 'POST', '/recent-searches', self::USER, $payload);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function getInvalidSearches(): array
    {
        return [
            'empty' => [[]],
            'blank text' => [['query' => '  ', 'conditions' => []]],
            'disabled or empty conditions only' => [['conditions' => [
                ['id' => 'a', 'query' => 'color = "red"', 'disabled' => true],
                ['id' => 'b', 'query' => ' '],
            ]]],
            'too long text' => [['query' => str_repeat('a', 1001)]],
            'too many conditions' => [['conditions' => array_fill(0, 31, ['id' => 'a', 'query' => 'color = "red"'])]],
            'too long condition' => [['conditions' => [['id' => 'a', 'query' => str_repeat('a', 4001)]]]],
            'condition without query' => [['query' => 'cats', 'conditions' => [['id' => 'a']]]],
        ];
    }

    public function testConditionsOnly(): void
    {
        $data = $this->apiJson('POST', '/recent-searches', self::USER, [
            'conditions' => [['id' => 'c1', 'query' => 'color = "red"', 'disabled' => false, 'inversed' => true]],
        ]);

        $this->assertSame([
            'query' => '',
            'conditions' => [['id' => 'c1', 'query' => 'color = "red"', 'inversed' => true]],
            'sortBy' => [],
        ], $data['data']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createRecentSearch(array $data, string $ownerId, string $usedAt): RecentSearch
    {
        $em = self::getEntityManager();
        $recentSearch = new RecentSearch();
        $recentSearch->setOwnerId($ownerId);
        $recentSearch->setData($data + ['query' => '', 'conditions' => [], 'sortBy' => []]);
        $recentSearch->setUsedAt(new \DateTimeImmutable($usedAt));
        $em->persist($recentSearch);
        $em->flush();

        return $recentSearch;
    }
}
