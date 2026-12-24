<?php

declare(strict_types=1);

namespace App\Tests\Unit\ElasticSearch;

use Alchemy\AuthBundle\Repository\GroupRepositoryInterface;
use Alchemy\AuthBundle\Repository\UserRepositoryInterface;
use App\Attribute\AttributeTypeRegistry;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeRegistry;
use App\Elasticsearch\BuiltInAttribute\FileFamilyBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\OwnerBuiltInAttribute;
use App\Elasticsearch\FacetHandler;
use App\Service\User\IdentityLookup;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use Elastica\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

class FacetHandlerTest extends TestCase
{
    public function testFilteredFacetsKeepTheFormatOfPlainOnes(): void
    {
        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([])),
            AttributeTypeRegistryTestFactory::create(),
            $this->createStub(TranslatorInterface::class),
            new NullLogger(),
        );

        $terms = [
            'meta' => ['displayName' => 'Salary'],
            'doc_count_error_upper_bound' => 0,
            'sum_other_doc_count' => 0,
            'buckets' => [['key' => '1000', 'doc_count' => 2]],
        ];

        $plain = $handler->normalizeBuckets([
            'salary_text_s' => $terms,
            'salary_text_s'.FacetHandler::MISSING_SUFFIX => ['doc_count' => 3],
        ]);
        $filtered = $handler->normalizeBuckets([
            'salary_text_s' => [
                'doc_count' => 5,
                FacetHandler::VISIBLE_AGG => $terms,
            ],
            'salary_text_s'.FacetHandler::MISSING_SUFFIX => [
                'doc_count' => 5,
                FacetHandler::VISIBLE_AGG => ['doc_count' => 3],
            ],
        ]);

        $this->assertSame([
            'salary_text_s' => [
                ...$terms,
                'missing_count' => 3,
            ],
        ], $plain);
        $this->assertSame($plain, $filtered);
    }

    /**
     * A single-valued field needs no "missing" aggregation: the documents out of every bucket,
     * returned or not, are the ones without a value.
     */
    public function testTheMissingCountOfASingleValuedFacetIsDeducedFromItsBuckets(): void
    {
        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([])),
            AttributeTypeRegistryTestFactory::create(),
            $this->createStub(TranslatorInterface::class),
            new NullLogger(),
        );

        $terms = [
            'doc_count_error_upper_bound' => 0,
            'sum_other_doc_count' => 4,
            'buckets' => [['key' => 'a', 'doc_count' => 2], ['key' => 'b', 'doc_count' => 1]],
        ];
        $histogram = [
            'buckets' => [['key' => 1_700_000_000_000, 'doc_count' => 6]],
            'interval' => '1y',
        ];
        $ranges = ['buckets' => [['key' => '0', 'doc_count' => 1]]];

        $facets = $handler->normalizeBuckets([
            'city_text_s' => $terms,
            'date_date_s' => $histogram,
            'full_text_s' => ['doc_count_error_upper_bound' => 0, 'sum_other_doc_count' => 0, 'buckets' => [['key' => 'a', 'doc_count' => 10]]],
            'filtered_text_s' => ['doc_count' => 8, FacetHandler::VISIBLE_AGG => $terms],
            'tags_text_m' => $terms,
            'place_geo-point_s' => $ranges,
        ], ['city_text_s', 'date_date_s', 'full_text_s', 'filtered_text_s', 'place_geo-point_s'], 10);

        $this->assertSame(3, $facets['city_text_s']['missing_count']);
        $this->assertSame(4, $facets['date_date_s']['missing_count']);
        $this->assertSame(0, $facets['full_text_s']['missing_count']);
        $this->assertSame(1, $facets['filtered_text_s']['missing_count']);
        $this->assertArrayNotHasKey('missing_count', $facets['tags_text_m']);
        $this->assertArrayNotHasKey('missing_count', $facets['place_geo-point_s']);
    }

    /**
     * The @owner facet requires the role set in API_ASSET_OWNER_PROPERTY_REQUIRED_ROLE, if any:
     * an anonymous user has none.
     *
     * @param list<string> $expectedAggregations
     */
    #[DataProvider('getOwnerFacetCases')]
    public function testBuiltInFacetsSkipTheAttributesDisabledForTheUser(string $requiredRole, array $expectedAggregations): void
    {
        $owner = new OwnerBuiltInAttribute($this->createIdentityLookup($this->createStub(UserRepositoryInterface::class)), $requiredRole);
        $owner->setSecurity($this->createStub(Security::class));

        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([
                OwnerBuiltInAttribute::KEY => fn (): OwnerBuiltInAttribute => $owner,
            ])),
            AttributeTypeRegistryTestFactory::create(),
            $this->createStub(TranslatorInterface::class),
            new NullLogger(),
        );

        $query = new Query();
        $deducedMissing = $handler->addBuiltInFacets($query);

        $this->assertSame($expectedAggregations, array_keys($query->toArray()['aggs'] ?? []));
        // An asset has a single owner: no "missing" aggregation
        $this->assertSame($expectedAggregations, $deducedMissing);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function getOwnerFacetCases(): iterable
    {
        yield 'no required role' => ['', [OwnerBuiltInAttribute::KEY]];
        yield 'required role missing' => ['admin', []];
    }

    /**
     * Keycloak refusing the token of the service account must not break the search: the owners are
     * listed by their identifier, the other facets are untouched.
     */
    public function testAFacetWhoseBuiltInAttributeFailsKeepsItsRawBuckets(): void
    {
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getUsersByIds')->willThrowException(new HttpException(401, '{"error":"HTTP 401 Unauthorized"}'));
        $owner = new OwnerBuiltInAttribute($this->createIdentityLookup($userRepository), '');
        $owner->setSecurity($this->createStub(Security::class));

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $family = new FileFamilyBuiltInAttribute($translator);

        $logger = $this->createRecordingLogger();
        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([
                OwnerBuiltInAttribute::KEY => fn (): OwnerBuiltInAttribute => $owner,
                FileFamilyBuiltInAttribute::KEY => fn (): FileFamilyBuiltInAttribute => $family,
            ])),
            AttributeTypeRegistryTestFactory::create(),
            $translator,
            $logger,
        );

        $ownerBuckets = [['key' => 'alice-id', 'doc_count' => 2], ['key' => 'bob-id', 'doc_count' => 1]];
        $facets = $handler->normalizeBuckets([
            OwnerBuiltInAttribute::KEY => [
                'meta' => ['displayName' => 'Owner', 'type' => KeywordAttributeType::NAME],
                'buckets' => $ownerBuckets,
            ],
            FileFamilyBuiltInAttribute::KEY => [
                'meta' => ['displayName' => 'Family', 'type' => KeywordAttributeType::NAME],
                'buckets' => [['key' => 'image', 'doc_count' => 3]],
            ],
        ]);

        $this->assertSame($ownerBuckets, $facets[OwnerBuiltInAttribute::KEY]['buckets']);
        $this->assertSame(
            [['key' => ['value' => 'image', 'label' => 'file_family.image'], 'doc_count' => 3]],
            $facets[FileFamilyBuiltInAttribute::KEY]['buckets'],
        );
        // IdentityLookup reports the cause as an error, the facet only warns
        $this->assertSame([[LogLevel::WARNING, OwnerBuiltInAttribute::KEY]], $logger->records);
    }

    public function testTheFoundValuesOfAFacetWhoseBuiltInAttributeFailsKeepTheirRawBuckets(): void
    {
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getUsersByIds')->willThrowException(new HttpException(401, 'Unauthorized'));
        $owner = new OwnerBuiltInAttribute($this->createIdentityLookup($userRepository), '');
        $owner->setSecurity($this->createStub(Security::class));

        $logger = $this->createRecordingLogger();
        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([
                OwnerBuiltInAttribute::KEY => fn (): OwnerBuiltInAttribute => $owner,
            ])),
            AttributeTypeRegistryTestFactory::create(),
            $this->createStub(TranslatorInterface::class),
            $logger,
        );

        $facet = $handler->getBuiltInFacetField(OwnerBuiltInAttribute::KEY);
        $this->assertNotNull($facet);
        $buckets = [['key' => 'alice-id', 'doc_count' => 2]];

        $this->assertSame($buckets, $handler->normalizeFoundBuckets($facet, $buckets));
        $this->assertSame([[LogLevel::WARNING, OwnerBuiltInAttribute::KEY]], $logger->records);
    }

    /**
     * Raw buckets have not been through the rights of the user: out of a failure of the identity
     * provider, a facet that cannot normalize them shows none.
     */
    public function testAFacetWhoseBuiltInAttributeFailsUnexpectedlyHasNoBucket(): void
    {
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getUsersByIds')->willThrowException(new \LogicException('Unexpected user'));
        $owner = new OwnerBuiltInAttribute($this->createIdentityLookup($userRepository), '');
        $owner->setSecurity($this->createStub(Security::class));

        $logger = $this->createRecordingLogger();
        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([
                OwnerBuiltInAttribute::KEY => fn (): OwnerBuiltInAttribute => $owner,
            ])),
            AttributeTypeRegistryTestFactory::create(),
            $this->createStub(TranslatorInterface::class),
            $logger,
        );

        $buckets = [['key' => 'alice-id', 'doc_count' => 2]];
        $facets = $handler->normalizeBuckets([
            OwnerBuiltInAttribute::KEY => [
                'meta' => ['displayName' => 'Owner', 'type' => KeywordAttributeType::NAME],
                'buckets' => $buckets,
            ],
            'city_text_s' => ['buckets' => $buckets],
        ]);

        $this->assertSame([], $facets[OwnerBuiltInAttribute::KEY]['buckets']);
        $this->assertSame($buckets, $facets['city_text_s']['buckets']);

        $facet = $handler->getBuiltInFacetField(OwnerBuiltInAttribute::KEY);
        $this->assertNotNull($facet);
        $this->assertSame([], $handler->normalizeFoundBuckets($facet, $buckets));
        $this->assertSame([
            [LogLevel::ERROR, OwnerBuiltInAttribute::KEY],
            [LogLevel::ERROR, OwnerBuiltInAttribute::KEY],
        ], $logger->records);
    }

    public function testAFacetWhoseTypeFailsHasNoBucket(): void
    {
        $failingType = new class extends TextAttributeType {
            public const string NAME = 'failing';

            public function normalizeBuckets(array $buckets): array
            {
                throw new \LogicException('Unexpected bucket');
            }
        };

        $logger = $this->createRecordingLogger();
        $handler = new FacetHandler(
            new BuiltInAttributeRegistry(new ServiceLocator([])),
            new AttributeTypeRegistry([
                TextAttributeType::NAME => new TextAttributeType(),
                $failingType::NAME => $failingType,
            ]),
            $this->createStub(TranslatorInterface::class),
            $logger,
        );

        $buckets = [['key' => 'a', 'doc_count' => 2]];
        $facets = $handler->normalizeBuckets([
            'broken_failing_s' => ['meta' => ['type' => $failingType::NAME], 'buckets' => $buckets],
            'city_text_s' => ['buckets' => $buckets],
        ]);

        $this->assertSame([], $facets['broken_failing_s']['buckets']);
        $this->assertSame($buckets, $facets['city_text_s']['buckets']);
        $this->assertSame([[LogLevel::ERROR, 'broken_failing_s']], $logger->records);
    }

    private function createIdentityLookup(UserRepositoryInterface $userRepository): IdentityLookup
    {
        return new IdentityLookup($userRepository, $this->createStub(GroupRepositoryInterface::class), new NullLogger());
    }

    /**
     * @return AbstractLogger&object{records: list<array{string, string|null}>}
     */
    private function createRecordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /**
             * The level and the facet of each record.
             *
             * @var list<array{string, string|null}>
             */
            public array $records = [];

            /**
             * @param array<string, mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $context['facet'] ?? null];
            }
        };
    }
}
