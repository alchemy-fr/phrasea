<?php

declare(strict_types=1);

namespace App\Tests\Unit\AQL;

use Alchemy\AuthBundle\Repository\GroupRepositoryInterface;
use Alchemy\AuthBundle\Repository\UserRepositoryInterface;
use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\GeoPointAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Elasticsearch\AbstractSearch;
use App\Elasticsearch\AQL\AQLConditionResolver;
use App\Elasticsearch\AQL\AQLParser;
use App\Elasticsearch\AQL\AQLToESQuery;
use App\Elasticsearch\AQL\DateNormalizer;
use App\Elasticsearch\AQL\Function\AQLFunctionRegistry;
use App\Elasticsearch\AQL\Function\SubstringFunction;
use App\Elasticsearch\AQL\InvalidAQLException;
use App\Elasticsearch\BuiltInAttribute\AssetStatusBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeRegistry;
use App\Elasticsearch\BuiltInAttribute\CollectionBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\CreatedAtBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\DeletedBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\DirectCollectionBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\FileFamilyBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\OwnerBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\SimilarBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\WorkspaceBuiltInAttribute;
use App\Elasticsearch\Query\Knn;
use App\Elasticsearch\SimilarAssetSearch;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Repository\Core\AssetRepository;
use App\Repository\Core\CollectionRepository;
use App\Service\User\IdentityLookup;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Service\ServiceLocatorTrait;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AQLToESQueryTest extends TestCase
{
    /**
     * Root collection.
     */
    private const string COLL_A = '2b2c8b1e-0000-4000-8000-00000000000a';

    /**
     * Child of {@see self::COLL_A}.
     */
    private const string COLL_B = '2b2c8b1e-0000-4000-8000-00000000000b';

    /**
     * A collection the user cannot read.
     */
    private const string COLL_SECRET = '2b2c8b1e-0000-4000-8000-00000000000c';

    private const array COLLECTION_PATHS = [
        self::COLL_A => '/'.self::COLL_A,
        self::COLL_B => '/'.self::COLL_A.'/'.self::COLL_B,
        self::COLL_SECRET => '/'.self::COLL_SECRET,
    ];

    /**
     * @param string|array<string, mixed> $expectedQuery
     */
    #[DataProvider('getCases')]
    public function testAQLToQuery(string $expression, string|array $expectedQuery, ?string $locale = null): void
    {
        if (is_string($expectedQuery)) {
            $this->expectExceptionMessage($expectedQuery);
        }

        $query = $this->convert($expression, $locale);
        if (!is_string($expectedQuery)) {
            $this->assertEquals($expectedQuery, $query);
        }
    }

    /**
     * Facet buckets of boolean fields are keyed 1/0: they must reach ES as real booleans.
     *
     * @param array<string, mixed> $expectedQuery
     */
    #[DataProvider('getBooleanCases')]
    public function testBooleanValuesAreSentAsBooleans(string $expression, array $expectedQuery): void
    {
        $this->assertSame($expectedQuery, $this->convert($expression));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function getBooleanCases(): iterable
    {
        yield 'true' => ['bool = true', ['term' => ['attrs._.bool_boolean_s' => true]]];
        yield 'int 1' => ['bool = 1', ['term' => ['attrs._.bool_boolean_s' => true]]];
        yield 'string "0"' => ['bool = "0"', ['term' => ['attrs._.bool_boolean_s' => false]]];
        yield 'list of ints' => ['bool IN (1, 0)', ['terms' => ['attrs._.bool_boolean_s' => [true, false]]]];
    }

    /**
     * A built-in attribute disabled for the user (@owner without the required role) does not
     * exist for them, unless the condition comes from an attribute filter rule.
     */
    #[DataProvider('getDisabledBuiltInCases')]
    public function testDisabledBuiltInAttributeIsUnknownToTheUser(string $expression): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Built-in field "@owner" not found');

        $this->convert($expression);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function getDisabledBuiltInCases(): iterable
    {
        yield 'criteria' => ['@owner = "u1"'];
        yield 'negated' => ['NOT (@owner = "u1")'];
        yield 'script' => ['@owner = number'];
    }

    public function testDisabledBuiltInAttributeAppliesInTrustedConditions(): void
    {
        $this->assertSame(
            ['term' => ['ownerId' => 'u1']],
            $this->convert('@owner = "u1"', options: [AQLToESQuery::OPT_TRUSTED_CONDITIONS => true]),
        );
    }

    /**
     * A collection the user cannot read matches no asset, exactly like an unknown one.
     */
    #[DataProvider('getUnreadableCollectionCases')]
    public function testUnreadableCollectionMatchesNoAssetLikeAnUnknownOne(string $attribute, string $field): void
    {
        foreach ([self::COLL_SECRET, '2b2c8b1e-0000-4000-8000-0000000000ff'] as $id) {
            $this->assertSame(
                ['term' => [$field => '/none']],
                $this->convert(sprintf('%s = "%s"', $attribute, $id)),
            );
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getUnreadableCollectionCases(): iterable
    {
        yield 'recursive' => ['@collection', 'collectionPaths'];
        yield 'direct' => ['@directCollection', 'collectionPaths.raw'];
    }

    /**
     * Attribute filter rules are written by an administrator: they apply whatever the user can read.
     */
    public function testUnreadableCollectionAppliesInTrustedConditions(): void
    {
        $this->assertSame(
            ['term' => ['collectionPaths' => '/'.self::COLL_SECRET]],
            $this->convert(sprintf('@collection = "%s"', self::COLL_SECRET), options: [AQLToESQuery::OPT_TRUSTED_CONDITIONS => true]),
        );
    }

    /**
     * An attribute filter rule naming an unknown collection cannot be applied (fail-closed).
     */
    public function testUnknownCollectionIsRefusedInTrustedConditions(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Invalid value for built-in field "collectionPaths": Collection not found');

        $this->convert('@collection = "2b2c8b1e-0000-4000-8000-0000000000ff"', options: [AQLToESQuery::OPT_TRUSTED_CONDITIONS => true]);
    }

    /**
     * The errors due to the condition itself are user errors (400), whose message does not dump the AST.
     */
    #[DataProvider('getInvalidConditionCases')]
    public function testInvalidConditionIsABadRequest(string $expression, string $expectedMessage, ?string $locale = null): void
    {
        try {
            $this->convert($expression, $locale);
            $this->fail('The condition must be refused');
        } catch (BadRequestHttpException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function getInvalidConditionCases(): iterable
    {
        yield 'division by zero' => ['@createdAt > 1 / 0', 'Division by zero'];
        yield 'division by a zero expression' => ['@createdAt > 2 / (1 - 1)', 'Division by zero'];
        yield 'division by zero in a script' => ['number > othernumber / 0', 'Division by zero'];
        yield 'non-numeric operand' => ['@createdAt > "a" + 1', 'Operator "+" expects numbers, got "a"'];
        yield 'boolean operand' => ['@createdAt > true * 2', 'Operator "*" expects numbers, got bool'];
        yield 'malformed interval' => ['@createdAt > DATE_ADD(NOW(), "1 hour")', 'Function "date_add" expects an ISO 8601 interval (e.g. "PT1H"), got "1 hour"'];
        yield 'numeric interval' => ['@createdAt > DATE_SUB(NOW(), 3600)', 'Function "date_sub" expects an ISO 8601 interval (e.g. "PT1H"), got "3600"'];
        yield 'invalid date' => ['@createdAt > DATE_ADD("garbage", "PT1H")', 'Function "date_add" expects a date, got "garbage"'];
        yield 'string substring start' => ['foo = SUBSTRING("hello", "1", 2)', 'Argument "start" of function "SUBSTRING" must be an integer, got "1"'];
        yield 'float substring length' => ['foo = SUBSTRING("hello", 1, 2.5)', 'Argument "length" of function "SUBSTRING" must be an integer, got float'];
        yield 'string substring start in a script' => ['foo = SUBSTRING(foo, "x")', 'Argument "start" of function "SUBSTRING" must be an integer, got "x"', 'fr'];
        yield 'missing argument in a script' => ['foo = SUBSTRING(foo)', 'Function "SUBSTRING" requires at least 2 argument(s)', 'fr'];
        yield 'function without script' => ['number > DATE_ADD(othernumber, "PT1H")', 'Function "date_add" is not supported in script conditions'];
        yield 'contains too long' => ['field CONTAINS "'.str_repeat('a', AQLToESQuery::MAX_WILDCARD_VALUE_LENGTH + 1).'"', sprintf('The value of operator "CONTAINS" is limited to %d characters', AQLToESQuery::MAX_WILDCARD_VALUE_LENGTH)];
        yield 'ends with too long' => ['field DOES NOT END WITH "'.str_repeat('a', AQLToESQuery::MAX_WILDCARD_VALUE_LENGTH + 1).'"', sprintf('The value of operator "NOT_ENDS_WITH" is limited to %d characters', AQLToESQuery::MAX_WILDCARD_VALUE_LENGTH)];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('getListLimitCases')]
    public function testListOfValuesIsLimited(string $field, \Closure $value, array $options): void
    {
        $list = static fn (int $count): string => implode(', ', array_map($value, range(1, $count)));

        $query = $this->convert(sprintf('%s IN (%s)', $field, $list(AQLToESQuery::MAX_LIST_VALUES)), options: $options);
        $this->assertCount(AQLToESQuery::MAX_LIST_VALUES, array_first($query['terms']));

        $this->expectException(InvalidAQLException::class);
        $this->expectExceptionMessage(sprintf('A list of values is limited to %d items', AQLToESQuery::MAX_LIST_VALUES));

        $this->convert(sprintf('%s IN (%s)', $field, $list(AQLToESQuery::MAX_LIST_VALUES + 1)), options: $options);
    }

    /**
     * @return iterable<string, array{string, \Closure(int): string, array<string, mixed>}>
     */
    public static function getListLimitCases(): iterable
    {
        $collectionId = static fn (int $i): string => sprintf('"2b2c8b1e-0000-4000-8000-%012d"', $i);

        yield 'built-in attribute' => ['@collection', $collectionId, []];
        yield 'attribute definition' => ['number', static fn (int $i): string => (string) $i, []];
        // Attribute filter rules are no exception.
        yield 'trusted conditions' => ['number', static fn (int $i): string => (string) $i, [AQLToESQuery::OPT_TRUSTED_CONDITIONS => true]];
    }

    public function testTrustedCollectionListIsLimited(): void
    {
        $this->expectException(InvalidAQLException::class);
        $this->expectExceptionMessage(sprintf('A list of values is limited to %d items', AQLToESQuery::MAX_LIST_VALUES));

        $this->convert(
            sprintf('@collection IN (%s)', implode(', ', array_fill(0, AQLToESQuery::MAX_LIST_VALUES + 1, '"'.self::COLL_A.'"'))),
            options: [AQLToESQuery::OPT_TRUSTED_CONDITIONS => true],
        );
    }

    /**
     * The collections of a list are loaded at once, not one query per value.
     */
    public function testCollectionListIsLoadedInOneCall(): void
    {
        $collectionRepository = $this->createMock(CollectionRepository::class);
        $collectionRepository->expects($this->once())
            ->method('findByIdsWithAncestors')
            ->with([self::COLL_A, self::COLL_B, self::COLL_SECRET])
            ->willReturnCallback($this->findCollectionStubs(...));

        $this->assertSame(
            ['terms' => ['collectionPaths' => [self::COLLECTION_PATHS[self::COLL_A], self::COLLECTION_PATHS[self::COLL_B], '/none']]],
            $this->convert(
                sprintf('@collection IN ("%s", "%s", "%s")', self::COLL_A, self::COLL_B, self::COLL_SECRET),
                collectionRepository: $collectionRepository,
            ),
        );
    }

    public function testWildcardValueUpToTheLimitIsAccepted(): void
    {
        $value = str_repeat('é', AQLToESQuery::MAX_WILDCARD_VALUE_LENGTH);

        $this->assertSame(
            ['wildcard' => ['attrs.fr.field_text_s.raw' => ['value' => '*'.$value.'*', 'boost' => 1.0, 'case_insensitive' => true]]],
            $this->convert(sprintf('field CONTAINS "%s"', $value), 'fr'),
        );
    }

    /**
     * The values of a script are parameters: the conditions of the same shape share their source,
     * hence a single compilation by Elasticsearch.
     */
    public function testScriptValuesArePassedAsParameters(): void
    {
        $first = $this->convert('number > othernumber * 2 + 1');
        $second = $this->convert('number > othernumber * 7 + 30');

        $source = 'if (doc["attrs._.number_number_s"].empty || doc["attrs._.othernumber_number_s"].empty) { return false; } return doc["attrs._.number_number_s"].value > ((doc["attrs._.othernumber_number_s"].value * params.v0) + params.v1);';
        $this->assertSame(['script' => ['script' => ['source' => $source, 'params' => ['v0' => 2, 'v1' => 1]]]], $first);
        $this->assertSame(['script' => ['script' => ['source' => $source, 'params' => ['v0' => 7, 'v1' => 30]]]], $second);
    }

    public function testScriptStringLiteralIsAParameter(): void
    {
        $this->assertSame(['script' => ['script' => [
            'source' => self::scriptSource('doc["attrs.fr.foo_text_s.raw"].value == (\'\' + doc["attrs.fr.field_text_s.raw"].value + params.v0)', ['attrs.fr.foo_text_s.raw', 'attrs.fr.field_text_s.raw']),
            'params' => ['v0' => "x'); doc.clear(); ('"],
        ]]], $this->convert('foo = CONCAT(field, "x\'); doc.clear(); (\'")', 'fr'));
    }

    /**
     * Without a search locale, a script reads a translatable field in each locale of its workspaces
     * and untranslated, the fields of an expression in the same locale.
     */
    public function testScriptReadsTranslatableFieldsInEachLocale(): void
    {
        $script = static fn (string $l): array => ['script' => ['script' => [
            'source' => self::scriptSource(
                sprintf('doc["attrs.%1$s.foo_text_s.raw"].value == aqlSubstring(doc["attrs.%1$s.field_text_s.raw"].value, params.v0, null)', $l),
                [sprintf('attrs.%s.foo_text_s.raw', $l), sprintf('attrs.%s.field_text_s.raw', $l)],
                true,
            ),
            'params' => ['v0' => 1],
        ]]];

        $this->assertSame(['bool' => [
            'minimum_should_match' => 1,
            'should' => [$script('it'), $script('de'), $script('_')],
        ]], $this->convert('foo = SUBSTRING(field, 1)'));
    }

    /**
     * "=" is an assignment in Painless, the other operators are written as in AQL.
     */
    #[DataProvider('getScriptOperatorCases')]
    public function testScriptComparisonOperator(string $operator, string $scriptOperator): void
    {
        $this->assertSame(['script' => ['script' => [
            'source' => self::scriptSource(sprintf('doc["attrs._.number_number_s"].value %s doc["attrs._.othernumber_number_s"].value', $scriptOperator), ['attrs._.number_number_s', 'attrs._.othernumber_number_s']),
        ]]], $this->convert(sprintf('number %s othernumber', $operator)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getScriptOperatorCases(): iterable
    {
        yield '=' => ['=', '=='];
        yield '!=' => ['!=', '!='];
        yield '<' => ['<', '<'];
        yield '<=' => ['<=', '<='];
        yield '>' => ['>', '>'];
        yield '>=' => ['>=', '>='];
    }

    /**
     * A text field has no doc values: a script reads its raw keyword sub-field.
     */
    public function testScriptReadsTheRawValueOfATextField(): void
    {
        $this->assertSame(['script' => ['script' => [
            'source' => 'if (doc["attrs.fr.foo_text_s.raw"].empty || doc["attrs.fr.field_text_s.raw"].empty) { return false; } return doc["attrs.fr.foo_text_s.raw"].value == doc["attrs.fr.field_text_s.raw"].value;',
        ]]], $this->convert('foo = field', 'fr'));
    }

    /**
     * Each field read is checked once, however many times the expression reads it.
     */
    public function testScriptChecksEachFieldOnce(): void
    {
        $this->assertSame(['script' => ['script' => [
            'source' => self::scriptSource('doc["attrs._.number_number_s"].value > ((doc["attrs._.othernumber_number_s"].value * doc["attrs._.number_number_s"].value) + doc["attrs._.othernumber_number_s"].value)', ['attrs._.number_number_s', 'attrs._.othernumber_number_s']),
        ]]], $this->convert('number > othernumber * number + othernumber'));
    }

    public function testScriptDeclaresSubstringOnce(): void
    {
        $query = $this->convert('foo = CONCAT(SUBSTRING(field, 0, 2), SUBSTRING(foo, 1))', 'fr');
        $source = $query['script']['script']['source'];

        $this->assertSame(1, substr_count($source, 'String aqlSubstring('));
        $this->assertStringStartsWith(new SubstringFunction()->getScriptDeclaration(), $source);
        $this->assertSame(self::scriptSource(
            'doc["attrs.fr.foo_text_s.raw"].value == (\'\' + aqlSubstring(doc["attrs.fr.field_text_s.raw"].value, params.v0, params.v1) + aqlSubstring(doc["attrs.fr.foo_text_s.raw"].value, params.v2, null))',
            ['attrs.fr.foo_text_s.raw', 'attrs.fr.field_text_s.raw'],
            true,
        ), $source);
    }

    /**
     * Painless divides integers as integers: a script divides as a constant does.
     */
    public function testScriptDivisionIsDecimal(): void
    {
        $this->assertSame(['script' => ['script' => [
            'source' => self::scriptSource('doc["attrs._.number_number_s"].value > ((doc["attrs._.othernumber_number_s"].value * 1.0 / doc["attrs._.n0_number_s"].value) * 1.0 / params.v0)', ['attrs._.number_number_s', 'attrs._.othernumber_number_s', 'attrs._.n0_number_s']),
            'params' => ['v0' => 2],
        ]]], $this->convert('number > othernumber / n0 / 2'));
    }

    /**
     * @param list<string> $fields
     */
    private static function scriptSource(string $expression, array $fields, bool $declareSubstring = false): string
    {
        return ($declareSubstring ? new SubstringFunction()->getScriptDeclaration().' ' : '')
            .sprintf('if (%s) { return false; } ', implode(' || ', array_map(static fn (string $f): string => sprintf('doc["%s"].empty', $f), $fields)))
            .sprintf('return %s;', $expression);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function convert(string $expression, ?string $locale = null, array $options = [], ?CollectionRepository $collectionRepository = null): array
    {
        $parser = new AQLParser();
        $result = $parser->parse($expression);
        $this->assertIsArray($result, 'Parse error');
        if (null === $collectionRepository) {
            $collectionRepository = $this->createStub(CollectionRepository::class);
            $collectionRepository->method('findByIdsWithAncestors')->willReturnCallback($this->findCollectionStubs(...));
        }
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($collectionRepository);
        $translator = $this->createStub(TranslatorInterface::class);
        $security = $this->createStub(Security::class);
        $collectionSecurity = $this->createStub(Security::class);
        $collectionSecurity->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute, mixed $subject = null): bool => $subject instanceof Collection && self::COLL_SECRET !== $subject->getId(),
        );

        $functionRegistry = new AQLFunctionRegistry();
        $functionRegistry->register(new MockNowFunction());

        $attributeTypeRegistry = AttributeTypeRegistryTestFactory::create();

        $container = new class([WorkspaceBuiltInAttribute::getKey() => fn () => new WorkspaceBuiltInAttribute($em), AssetStatusBuiltInAttribute::getKey() => fn () => new AssetStatusBuiltInAttribute($translator), DeletedBuiltInAttribute::getKey() => fn () => new DeletedBuiltInAttribute(), CreatedAtBuiltInAttribute::getKey() => fn () => new CreatedAtBuiltInAttribute(), CollectionBuiltInAttribute::getKey() => fn () => new CollectionBuiltInAttribute($em, $collectionSecurity), DirectCollectionBuiltInAttribute::getKey() => fn () => new DirectCollectionBuiltInAttribute($em, $collectionSecurity), FileFamilyBuiltInAttribute::getKey() => fn () => new FileFamilyBuiltInAttribute($translator), SimilarBuiltInAttribute::getKey() => fn () => $this->createSimilarBuiltInAttribute(), OwnerBuiltInAttribute::getKey() => fn () => $this->createDisabledOwnerBuiltInAttribute($security)]) implements ServiceProviderInterface {
            use ServiceLocatorTrait;
        };
        $builtInAttributeRegistry = new BuiltInAttributeRegistry($container);

        $esQueryConverter = new AQLToESQuery(new AQLConditionResolver(
            $builtInAttributeRegistry, $functionRegistry, $attributeTypeRegistry, new DateNormalizer()));

        $fieldClusters = [
            [
                'fields' => [
                    'attrs.{l}.foo_text_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(TextAttributeType::NAME),
                    ],
                    'attrs.{l}.field_text_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(TextAttributeType::NAME),
                    ],
                    'attrs._.number_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                    'attrs._.othernumber_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                    'attrs._.n0_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                    'attrs._.n1_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                    'attrs._.n2_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                    'attrs._.n3_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                    'attrs.{l}.hybrid_text_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(TextAttributeType::NAME),
                    ],
                    'attrs._.location_geo-point_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(GeoPointAttributeType::NAME),
                    ],
                    'attrs._.date_date_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(DateAttributeType::NAME),
                    ],
                    'attrs._.bool_boolean_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(BooleanAttributeType::NAME),
                    ],
                ],
                'w' => [],
                'locales' => ['it', 'de'],
            ],
            [
                'fields' => [
                    'attrs.{l}.www_text_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(TextAttributeType::NAME),
                    ],
                    'attrs.{l}.hybrid_number_s' => [
                        'type' => $attributeTypeRegistry->getStrictType(NumberAttributeType::NAME),
                    ],
                ],
                'w' => ['4242'],
                'locales' => ['fr'],
            ],
        ];

        return $esQueryConverter->createQuery($fieldClusters, $result['data'], [
            'locale' => $locale,
            ...$options,
        ])->toArray();
    }

    /**
     * Requires a role that an anonymous user lacks.
     */
    private function createDisabledOwnerBuiltInAttribute(Security $security): OwnerBuiltInAttribute
    {
        $attribute = new OwnerBuiltInAttribute(new IdentityLookup($this->createStub(UserRepositoryInterface::class), $this->createStub(GroupRepositoryInterface::class), new NullLogger()), 'admin');
        $attribute->setSecurity($security);

        return $attribute;
    }

    private function createSimilarBuiltInAttribute(): SimilarBuiltInAttribute
    {
        $repository = $this->createMock(AssetRepository::class);
        $repository->method('find')->willReturn(new Asset());

        $similarAssetSearch = $this->createMock(SimilarAssetSearch::class);
        $similarAssetSearch->method('createKnnQuery')->willReturn(new Knn('embedding', [0.1, 0.2], 500));

        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturn(true);

        $attribute = new SimilarBuiltInAttribute($repository, $similarAssetSearch);
        $attribute->setSecurity($security);

        return $attribute;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, Collection>
     */
    private function findCollectionStubs(array $ids): array
    {
        $collections = [];
        foreach ($ids as $id) {
            if (!isset(self::COLLECTION_PATHS[$id])) {
                continue;
            }

            $collection = $this->createStub(Collection::class);
            $collection->method('getId')->willReturn($id);
            $collection->method('getAbsolutePath')->willReturn(self::COLLECTION_PATHS[$id]);
            $collections[$id] = $collection;
        }

        return $collections;
    }

    /**
     * @return list<array{0: string, 1: string|array<string, mixed>, 2?: string}>
     */
    public static function getCases(): array
    {
        return [
            // @collection is recursive: the "collectionPaths" field is analyzed
            // with a path_hierarchy tokenizer, so descendants match too.
            ['@collection = "'.self::COLL_A.'"', [
                'term' => ['collectionPaths' => '/'.self::COLL_A],
            ]],
            ['@collection IN ("'.self::COLL_A.'", "'.self::COLL_B.'")', [
                'terms' => ['collectionPaths' => [
                    '/'.self::COLL_A,
                    '/'.self::COLL_A.'/'.self::COLL_B,
                ]],
            ]],
            // @directCollection targets the raw keyword sub field: only assets
            // directly attached to the given collections match.
            ['@directCollection = "'.self::COLL_A.'"', [
                'term' => ['collectionPaths.raw' => '/'.self::COLL_A],
            ]],
            ['@directCollection IN ("'.self::COLL_A.'", "'.self::COLL_B.'")', [
                'terms' => ['collectionPaths.raw' => [
                    '/'.self::COLL_A,
                    '/'.self::COLL_A.'/'.self::COLL_B,
                ]],
            ]],
            ['@directCollection NOT IN ("'.self::COLL_B.'")', [
                'bool' => [
                    'must_not' => [
                        ['terms' => ['collectionPaths.raw' => [
                            '/'.self::COLL_A.'/'.self::COLL_B,
                        ]]],
                    ],
                ],
            ]],
            ['@directCollection != "'.self::COLL_A.'"', [
                'bool' => [
                    'must_not' => [
                        ['term' => ['collectionPaths.raw' => '/'.self::COLL_A]],
                    ],
                ],
            ]],
            ['@directCollection EXISTS', [
                'exists' => ['field' => 'collectionPaths.raw'],
            ]],
            ['@directCollection = "not-an-uuid"', 'Invalid collection ID'],
            ['@directCollection IN ("'.self::COLL_A.'", "2b2c8b1e-0000-4000-8000-0000000000ff")', [
                'terms' => ['collectionPaths.raw' => ['/'.self::COLL_A, '/none']],
            ]],
            ['@directCollection CONTAINS "foo"', 'Operator "CONTAINS" not supported for field type "collection_path"'],
            ['@similar = "fa2a50ea-ec37-45a1-8fbc-227344e25e9d"', [
                'knn' => [
                    'field' => 'embedding',
                    'query_vector' => [0.1, 0.2],
                    'num_candidates' => 500,
                ],
            ]],
            ['date < "YYYY-88-88"', 'Invalid date value "YYYY-88-88"'],
            ['date < "9999-88-88"', [
                'range' => [
                    'attrs._.date_date_s' => ['lt' => '10006-06-27'],
                ],
            ]],
            ['date < ""', 'Invalid date value ""'],
            ['date < "2015"', [
                'range' => [
                    'attrs._.date_date_s' => ['lt' => 2015],
                ],
            ]],
            ['date=  "2015"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date=  "2015-05"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date="2015-05-22"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05-22',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date="2015-05-22 15"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05-22T15',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date="2015-05-22T15"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05-22T15',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date="2015-05-22T10:05"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05-22T10:05',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date="2015-05-22T10:05:42"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05-22T10:05:42',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date="2015-05-22 10:05:42"', [
                'prefix' => [
                    'attrs._.date_date_s.raw' => [
                        'value' => '2015-05-22T10:05:42',
                        'boost' => 1.0,
                    ],
                ],
            ]],
            ['date !=  "2015"', [
                'bool' => [
                    'must_not' => [
                        [
                            'prefix' => [
                                'attrs._.date_date_s.raw' => [
                                    'value' => '2015',
                                    'boost' => 1.0,
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
            ['date !=  "2015-05"', [
                'bool' => [
                    'must_not' => [
                        [
                            'prefix' => [
                                'attrs._.date_date_s.raw' => [
                                    'value' => '2015-05',
                                    'boost' => 1.0,
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
            ['date !=  "2015-05-22"', [
                'bool' => [
                    'must_not' => [
                        [
                            'prefix' => [
                                'attrs._.date_date_s.raw' => [
                                    'value' => '2015-05-22',
                                    'boost' => 1.0,
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
            ['foo="bar"', [
                'term' => [
                    'attrs.fr.foo_text_s.raw' => 'bar',
                ],
            ], 'fr'],
            ['@workspace="42"', [
                'term' => ['workspaceId' => '42'],
            ]],
            ['@family="image"', [
                'term' => ['fileFamily' => 'image'],
            ]],
            ['@family IN ("audio", "video")', [
                'terms' => ['fileFamily' => ['audio', 'video']],
            ]],
            ['@workspace=SUBSTRING("42aa", 0, 2)', [
                'term' => ['workspaceId' => '42'],
            ]],
            ['@workspace= NULL', [
                'term' => ['workspaceId' => null],
            ]],
            ['@workspace= null', [
                'term' => ['workspaceId' => null],
            ]],
            ['@deleted = true', [
                'bool' => [
                    'must' => [
                        [
                            'bool' => [
                                'minimum_should_match' => 1,
                                'should' => [
                                    ['term' => ['ownerId' => AbstractSearch::NO_AUTH]],
                                ],
                            ],
                        ],
                        ['bool' => [
                            'should' => [
                                ['term' => ['deleted' => true]],
                                ['term' => ['collectionDeleted' => true]],
                            ],
                        ]],
                    ],
                ],
            ]],
            ['@deleted = false', [
                'bool' => [
                    'must' => [
                        ['term' => ['deleted' => false]],
                        ['term' => ['collectionDeleted' => false]],
                    ],
                ],
            ]],
            ['@assetStatus IN (0, 1)', [
                'bool' => [
                    'minimum_should_match' => 1,
                    'should' => [
                        [
                            'bool' => [
                                'must' => [
                                    ['term' => ['status' => 0]],
                                ],
                            ],
                        ], [
                            'bool' => [
                                'must' => [
                                    ['term' => ['status' => 1]],
                                    ['term' => ['ownerId' => AbstractSearch::NO_AUTH]],
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
            ['bool = null', [
                'bool' => [
                    'must_not' => [
                        [
                            'exists' => ['field' => 'attrs._.bool_boolean_s'],
                        ],
                    ],
                ],
            ]],
            ['bool = true', [
                'term' => ['attrs._.bool_boolean_s' => true],
            ]],
            ['bool = false', [
                'term' => ['attrs._.bool_boolean_s' => false],
            ]],
            ['bool = "maybe"', 'Invalid boolean value "maybe"'],
            ['@createdAt<="2025-01-16"', [
                'range' => ['createdAt' => [
                    'lte' => '2025-01-16',
                ]],
            ]],
            ['@createdAt<= (42) - 5 - 5', [
                'range' => ['createdAt' => [
                    'lte' => (42 - 5 - 5) * 1000,
                ]],
            ]],
            ['field IN (true, false)', [
                'bool' => [
                    'should' => [
                        ['terms' => ['attrs.it.field_text_s.raw' => [true, false]]],
                        ['terms' => ['attrs.de.field_text_s.raw' => [true, false]]],
                        ['terms' => ['attrs._.field_text_s.raw' => [true, false]]],
                    ],
                ],
            ]],
            ['field IN (true, null)', [
                'bool' => [
                    'should' => [
                        ['terms' => ['attrs.it.field_text_s.raw' => [true, null]]],
                        ['terms' => ['attrs.de.field_text_s.raw' => [true, null]]],
                        ['terms' => ['attrs._.field_text_s.raw' => [true, null]]],
                    ],
                ],
            ]],
            ['field IN (true, n1)', 'Unsupported operator "IN" in script conditions'],
            ['field CONTAINS "big world"', [
                'bool' => [
                    'should' => [
                        ['wildcard' => ['attrs.it.field_text_s.raw' => ['value' => '*big world*', 'boost' => 1.0, 'case_insensitive' => true]]],
                        ['wildcard' => ['attrs.de.field_text_s.raw' => ['value' => '*big world*', 'boost' => 1.0, 'case_insensitive' => true]]],
                        ['wildcard' => ['attrs._.field_text_s.raw' => ['value' => '*big world*', 'boost' => 1.0, 'case_insensitive' => true]]],
                    ],
                ],
            ]],
            ['field CONTAINS "a*b?c (d): e/f"', [
                'wildcard' => ['attrs.fr.field_text_s.raw' => ['value' => '*a\\*b\\?c (d): e/f*', 'boost' => 1.0, 'case_insensitive' => true]],
            ], 'fr'],
            ['field DOES NOT CONTAIN "big world"', [
                'bool' => [
                    'must_not' => [
                        ['wildcard' => ['attrs.fr.field_text_s.raw' => ['value' => '*big world*', 'boost' => 1.0, 'case_insensitive' => true]]],
                    ],
                ],
            ], 'fr'],
            ['field CONTAINS "Big World" CASE SENSITIVE', [
                'wildcard' => ['attrs.fr.field_text_s.raw' => ['value' => '*Big World*', 'boost' => 1.0]],
            ], 'fr'],
            ['field DOES NOT START WITH "Big" CASE SENSITIVE', [
                'bool' => [
                    'must_not' => [
                        ['prefix' => ['attrs.fr.field_text_s.raw' => ['value' => 'Big', 'boost' => 1.0]]],
                    ],
                ],
            ], 'fr'],
            ['field MATCHES "Big" CASE SENSITIVE', 'CASE SENSITIVE is not supported with operator "MATCHES"'],
            ['field MATCHES "big world"', [
                'match' => ['attrs.fr.field_text_s' => ['query' => 'big world', 'operator' => 'and']],
            ], 'fr'],
            ['field DOES NOT MATCH "big world"', [
                'bool' => [
                    'must_not' => [
                        ['match' => ['attrs.fr.field_text_s' => ['query' => 'big world', 'operator' => 'and']]],
                    ],
                ],
            ], 'fr'],
            ['field ENDS WITH "world"', [
                'bool' => [
                    'should' => [
                        ['wildcard' => ['attrs.it.field_text_s.raw' => ['value' => '*world', 'boost' => 1.0, 'case_insensitive' => true]]],
                        ['wildcard' => ['attrs.de.field_text_s.raw' => ['value' => '*world', 'boost' => 1.0, 'case_insensitive' => true]]],
                        ['wildcard' => ['attrs._.field_text_s.raw' => ['value' => '*world', 'boost' => 1.0, 'case_insensitive' => true]]],
                    ],
                ],
            ]],
            ['field ENDS WITH "a*b?"', [
                'wildcard' => ['attrs.fr.field_text_s.raw' => ['value' => '*a\\*b\\?', 'boost' => 1.0, 'case_insensitive' => true]],
            ], 'fr'],
            ['field DOES NOT END WITH "World" CASE SENSITIVE', [
                'bool' => [
                    'must_not' => [
                        ['wildcard' => ['attrs.fr.field_text_s.raw' => ['value' => '*World', 'boost' => 1.0]]],
                    ],
                ],
            ], 'fr'],
            ['field HAS ALL OF ("a", "b")', [
                'bool' => [
                    'must' => [
                        ['term' => ['attrs.fr.field_text_s.raw' => 'a']],
                        ['term' => ['attrs.fr.field_text_s.raw' => 'b']],
                    ],
                ],
            ], 'fr'],
            ['field IS ANY OF ("a", "b")', [
                'terms' => ['attrs.fr.field_text_s.raw' => ['a', 'b']],
            ], 'fr'],
            ['field IS NONE OF ("a")', [
                'bool' => [
                    'must_not' => [
                        ['terms' => ['attrs.fr.field_text_s.raw' => ['a']]],
                    ],
                ],
            ], 'fr'],
            ['field IS "a"', [
                'term' => ['attrs.fr.field_text_s.raw' => 'a'],
            ], 'fr'],
            ['field IS NOT "a"', [
                'bool' => [
                    'must_not' => [
                        ['term' => ['attrs.fr.field_text_s.raw' => 'a']],
                    ],
                ],
            ], 'fr'],
            ['field IS EMPTY', [
                'bool' => [
                    'must_not' => [
                        ['exists' => ['field' => 'attrs.fr.field_text_s']],
                    ],
                ],
            ], 'fr'],
            ['field IS NOT EMPTY', [
                'exists' => ['field' => 'attrs.fr.field_text_s'],
            ], 'fr'],
            ['field STARTS WITH "big world"', [
                'bool' => [
                    'should' => [
                        ['prefix' => ['attrs.it.field_text_s.raw' => ['value' => 'big world', 'boost' => 1.0, 'case_insensitive' => true]]],
                        ['prefix' => ['attrs.de.field_text_s.raw' => ['value' => 'big world', 'boost' => 1.0, 'case_insensitive' => true]]],
                        ['prefix' => ['attrs._.field_text_s.raw' => ['value' => 'big world', 'boost' => 1.0, 'case_insensitive' => true]]],
                    ],
                ],
            ]],
            ['number > othernumber', [
                'script' => [
                    'script' => [
                        'source' => self::scriptSource('doc["attrs._.number_number_s"].value > doc["attrs._.othernumber_number_s"].value', ['attrs._.number_number_s', 'attrs._.othernumber_number_s']),
                    ],
                ],
            ]],
            ['number > othernumber * 2', [
                'script' => [
                    'script' => [
                        'source' => self::scriptSource('doc["attrs._.number_number_s"].value > (doc["attrs._.othernumber_number_s"].value * params.v0)', ['attrs._.number_number_s', 'attrs._.othernumber_number_s']),
                        'params' => ['v0' => 2],
                    ],
                ],
            ]],
            ['number > othernumber * (2 + 1)', [
                'script' => [
                    'script' => [
                        'source' => self::scriptSource('doc["attrs._.number_number_s"].value > (doc["attrs._.othernumber_number_s"].value * params.v0)', ['attrs._.number_number_s', 'attrs._.othernumber_number_s']),
                        'params' => ['v0' => 3],
                    ],
                ],
            ]],
            ['n0 > n1 * (n2 + n3)', [
                'script' => [
                    'script' => [
                        'source' => self::scriptSource('doc["attrs._.n0_number_s"].value > (doc["attrs._.n1_number_s"].value * (doc["attrs._.n2_number_s"].value + doc["attrs._.n3_number_s"].value))', ['attrs._.n0_number_s', 'attrs._.n1_number_s', 'attrs._.n2_number_s', 'attrs._.n3_number_s']),
                    ],
                ],
            ]],
            ['n0 > n1 * (n2 + n3)', [
                'script' => [
                    'script' => [
                        'source' => self::scriptSource('doc["attrs._.n0_number_s"].value > (doc["attrs._.n1_number_s"].value * (doc["attrs._.n2_number_s"].value + doc["attrs._.n3_number_s"].value))', ['attrs._.n0_number_s', 'attrs._.n1_number_s', 'attrs._.n2_number_s', 'attrs._.n3_number_s']),
                    ],
                ],
            ]],
            ['@createdAt > now() * 8 - 3', [
                'range' => ['createdAt' => [
                    'gt' => (MockNowFunction::VALUE * 8 - 3) * 1000,
                ]],
            ]],
            ['foo MATCHES SUBSTRING("hello", 1, 2)', [
                'multi_match' => [
                    'query' => 'el',
                    'fields' => ['attrs.*.foo_text_s'],
                    'operator' => 'and',
                ],
            ]],
            ['@createdAt > DATE_ADD(NOW(), "PT1H")', [
                'range' => ['createdAt' => [
                    'gt' => (MockNowFunction::VALUE + 3600) * 1000,
                ]],
            ]],
            ['@createdAt > DATE_SUB(NOW(), "PT1M")', [
                'range' => ['createdAt' => [
                    'gt' => (MockNowFunction::VALUE - 60) * 1000,
                ]],
            ]],
            ['foo = SUBSTRING(foo, 1, 2)', [
                'script' => [
                    'script' => ['source' => self::scriptSource('doc["attrs.fr.foo_text_s.raw"].value == aqlSubstring(doc["attrs.fr.foo_text_s.raw"].value, params.v0, params.v1)', ['attrs.fr.foo_text_s.raw'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                ],
            ], 'fr'],
            ['www = SUBSTRING(foo, 1, 2)', [
                'bool' => [
                    'must' => [
                        [
                            'script' => [
                                'script' => ['source' => self::scriptSource('doc["attrs.fr.www_text_s.raw"].value == aqlSubstring(doc["attrs.fr.foo_text_s.raw"].value, params.v0, params.v1)', ['attrs.fr.www_text_s.raw', 'attrs.fr.foo_text_s.raw'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                            ],
                        ],
                        [
                            'terms' => [
                                'workspaceId' => ['4242'],
                            ],
                        ],
                    ],
                ],
            ], 'fr'],
            ['www = SUBSTRING(hybrid, 1, 2)', [
                'bool' => [
                    'minimum_should_match' => 1,
                    'should' => [
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'script' => [
                                            'script' => ['source' => self::scriptSource('doc["attrs.fr.www_text_s.raw"].value == aqlSubstring(doc["attrs.fr.hybrid_text_s.raw"].value, params.v0, params.v1)', ['attrs.fr.www_text_s.raw', 'attrs.fr.hybrid_text_s.raw'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                                        ],
                                    ],
                                    [
                                        'terms' => [
                                            'workspaceId' => ['4242'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'script' => [
                                            'script' => ['source' => self::scriptSource('doc["attrs.fr.www_text_s.raw"].value == aqlSubstring(doc["attrs.fr.hybrid_number_s"].value, params.v0, params.v1)', ['attrs.fr.www_text_s.raw', 'attrs.fr.hybrid_number_s'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                                        ],
                                    ],
                                    [
                                        'terms' => [
                                            'workspaceId' => ['4242'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 'fr'],
            ['foo = SUBSTRING(hybrid, 1, 2)', [
                'bool' => [
                    'minimum_should_match' => 1,
                    'should' => [
                        [
                            'script' => [
                                'script' => ['source' => self::scriptSource('doc["attrs.fr.foo_text_s.raw"].value == aqlSubstring(doc["attrs.fr.hybrid_text_s.raw"].value, params.v0, params.v1)', ['attrs.fr.foo_text_s.raw', 'attrs.fr.hybrid_text_s.raw'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                            ],
                        ],
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'script' => [
                                            'script' => ['source' => self::scriptSource('doc["attrs.fr.foo_text_s.raw"].value == aqlSubstring(doc["attrs.fr.hybrid_number_s"].value, params.v0, params.v1)', ['attrs.fr.foo_text_s.raw', 'attrs.fr.hybrid_number_s'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                                        ],
                                    ],
                                    [
                                        'terms' => [
                                            'workspaceId' => ['4242'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 'fr'],
            ['hybrid = SUBSTRING(foo, 1, 2)', [
                'bool' => [
                    'minimum_should_match' => 1,
                    'should' => [
                        [
                            'script' => [
                                'script' => ['source' => self::scriptSource('doc["attrs.fr.hybrid_text_s.raw"].value == aqlSubstring(doc["attrs.fr.foo_text_s.raw"].value, params.v0, params.v1)', ['attrs.fr.hybrid_text_s.raw', 'attrs.fr.foo_text_s.raw'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                            ],
                        ],
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'script' => [
                                            'script' => ['source' => self::scriptSource('doc["attrs.fr.hybrid_number_s"].value == aqlSubstring(doc["attrs.fr.foo_text_s.raw"].value, params.v0, params.v1)', ['attrs.fr.hybrid_number_s', 'attrs.fr.foo_text_s.raw'], true), 'params' => ['v0' => 1, 'v1' => 2]],
                                        ],
                                    ],
                                    [
                                        'terms' => [
                                            'workspaceId' => ['4242'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 'fr'],
            [
                'location WITHIN CIRCLE (48.8, 2.32, "10km")',
                [
                    'geo_distance' => [
                        'distance' => '10km',
                        'attrs._.location_geo-point_s' => [
                            'lat' => 48.8,
                            'lon' => 2.32,
                        ],
                    ],
                ],
            ],
            [
                'location WITHIN RECTANGLE (1.1, 1.2, 2.1, 2.2)',
                [
                    'geo_bounding_box' => [
                        'attrs._.location_geo-point_s' => [
                            'top_left' => ['lat' => 1.1, 'lon' => 1.2],
                            'bottom_right' => ['lat' => 2.1, 'lon' => 2.2],
                        ],
                    ],
                ],
            ],
            [
                'date CONTAINS "2023-10-01"',
                'Operator "CONTAINS" not supported for field type "date"',
            ],
            [
                'date START WITH "2023-10-01"',
                'Operator "STARTS_WITH" not supported for field type "date"',
            ],
            [
                'date ENDS WITH "01"',
                'Operator "ENDS_WITH" not supported for field type "date"',
            ],
            [
                'number MATCHES "1"',
                'Operator "MATCHES" not supported for field type "number"',
            ],
        ];
    }
}
