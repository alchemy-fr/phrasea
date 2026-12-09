<?php

declare(strict_types=1);

namespace App\Tests\Unit\ElasticSearch;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Api\Model\Output\ApiMetaWrapperOutput;
use App\Elasticsearch\SearchDebugMeta;
use App\Elasticsearch\SearchTimings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class SearchDebugMetaTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testTheQueryIsOnlyExposedInDebugModeOrToTech(bool $debug, bool $tech, bool $expected): void
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')
            ->willReturnCallback(static fn (mixed $attribute): bool => $tech && JwtUser::ROLE_TECH === $attribute);

        $searchDebugMeta = new SearchDebugMeta($authorizationChecker, $debug);
        $response = new ApiMetaWrapperOutput(new \ArrayIterator([]));
        $searchDebugMeta->apply($response, ['query' => ['term' => ['client' => 'ACME']]], new SearchTimings(12.345, 10.04, 7));

        $this->assertSame($expected, $searchDebugMeta->isAllowed());
        if ($expected) {
            $this->assertSame([
                SearchDebugMeta::META_KEY => [
                    'query' => ['query' => ['term' => ['client' => 'ACME']]],
                    'timings' => ['search' => 12.3, 'es' => 10.0, 'took' => 7],
                ],
            ], $response->getMeta());
        } else {
            $this->assertSame([], $response->getMeta());
        }
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function provideCases(): iterable
    {
        yield 'standard user' => [false, false, false];
        yield 'tech user' => [false, true, true];
        yield 'debug mode' => [true, false, true];
        yield 'tech user in debug mode' => [true, true, true];
    }

    public function testTheProfileIsAddedWhenTheSearchWasProfiled(): void
    {
        $searchDebugMeta = new SearchDebugMeta($this->createStub(AuthorizationCheckerInterface::class), true);
        $response = new ApiMetaWrapperOutput(new \ArrayIterator([]));
        $profile = ['shards' => [['id' => '[node][asset][0]', 'searches' => []]]];
        $searchDebugMeta->apply($response, [], new SearchTimings(5.0, 4.0, 3, $profile));

        $this->assertSame($profile, $response->getMeta()[SearchDebugMeta::META_KEY]['profile']);
    }
}
