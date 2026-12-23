<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute;

use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\AttributeEntriesValidator;
use App\Attribute\BatchEntriesSimulator;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Workspace;
use App\Model\AssetTypeEnum;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type EntryRow from BatchEntriesSimulator
 */
class BatchEntriesSimulatorTest extends TestCase
{
    private const string ASSET = 'asset-1';
    private const string OTHER_ASSET = 'asset-2';

    private BatchEntriesSimulator $simulator;
    private Workspace $workspace;
    private AttributeDefinition $definition;

    protected function setUp(): void
    {
        $this->simulator = new BatchEntriesSimulator(AttributeTypeRegistryTestFactory::create());
        $this->workspace = new Workspace();
        $this->definition = $this->definition();
    }

    public function testAddAppendsAValue(): void
    {
        $this->assertSame(['' => 3], $this->counts([self::row('a'), self::row('b')], [
            self::action('add', 'c'),
        ]));
    }

    public function testAddIgnoresAValueTheAssetAlreadyHas(): void
    {
        $this->assertSame(['' => 2], $this->counts([self::row('a'), self::row('b')], [
            self::action('add', ' a '),
            self::action('add', 'b'),
        ]));
    }

    public function testAddIgnoresAnEmptyValue(): void
    {
        $this->assertSame(['' => 1], $this->counts([self::row('a')], [
            self::action('add', '  '),
        ]));
    }

    public function testAddKeepsTheValueOfAnotherLocaleOrStatus(): void
    {
        $this->definition->setTranslatable(true);

        $this->assertSame(['fr' => 1, 'en' => 1], $this->counts([
            self::row('a', locale: 'fr'),
            self::row('a', locale: 'en', status: Attribute::STATUS_REVIEW_PENDING),
        ], [
            self::action('add', 'a', ['locale' => 'en']),
        ]));
    }

    public function testAddOfASuggestionIsNoValue(): void
    {
        $this->assertSame(['' => 1], $this->counts([self::row('a')], [
            self::action('add', 'b', ['status' => 'review_pending']),
        ]));
    }

    public function testAddSkipsAnAssetOutOfTheTargetOfTheDefinition(): void
    {
        $this->definition->setTarget(AssetTypeEnum::Story);

        [$rows, $touched] = $this->simulate([], [self::action('add', 'a')]);

        $this->assertSame([], $rows[self::ASSET][$this->definition->getId()] ?? []);
        $this->assertArrayHasKey($this->definition->getId(), $touched[self::ASSET]);
    }

    public function testSetWithAListReplacesEveryLocaleOfTheStatus(): void
    {
        $this->definition->setTranslatable(true);

        $this->assertSame(['en' => 2], $this->counts([
            self::row('a', locale: 'fr'),
            self::row('b', locale: 'en'),
            self::row('c', locale: 'fr', status: Attribute::STATUS_REVIEW_PENDING),
        ], [
            self::action('set', ['x', 'y', ''], ['locale' => 'en']),
        ]));
    }

    public function testSetWithAListOfSuggestionsKeepsTheValues(): void
    {
        $this->assertSame(['' => 1], $this->counts([
            self::row('a'),
            self::row('b', status: Attribute::STATUS_REVIEW_PENDING),
        ], [
            self::action('set', ['x', 'y'], ['status' => 'review_pending']),
        ]));
    }

    public function testSetWithoutAListIsLeftOut(): void
    {
        $this->assertSame(['' => 1], $this->counts([self::row('a')], [
            self::action('set', 'x'),
        ]));
    }

    public function testSetOfAnAttributeKeepsTheCount(): void
    {
        $this->assertSame(['' => 2], $this->counts([self::row('a', id: 'attr-1'), self::row('b')], [
            self::action('set', 'x', ['id' => 'attr-1']),
        ]));
    }

    public function testSetOfAnAttributeWithAnEmptyValueRemovesIt(): void
    {
        $this->assertSame(['' => 1], $this->counts([self::row('a', id: 'attr-1'), self::row('b')], [
            self::action('set', '', ['id' => 'attr-1']),
        ]));
    }

    public function testSetOfASuggestionByAUserMakesItAValue(): void
    {
        $this->assertSame(['' => 2], $this->counts([
            self::row('a'),
            self::row('b', id: 'attr-1', status: Attribute::STATUS_REVIEW_PENDING),
        ], [
            self::action('set', 'b', ['id' => 'attr-1', 'origin' => 'human']),
        ]));
    }

    public function testSetOfAnAttributeOfAnotherAssetIsLeftOut(): void
    {
        [, $touched] = $this->simulate([self::row('a', id: 'attr-1')], [
            self::action('set', '', ['id' => 'attr-1', 'assets' => [self::OTHER_ASSET]]),
        ]);

        $this->assertSame([], $touched);
    }

    public function testDeleteRemovesEveryValue(): void
    {
        $this->assertSame([], $this->counts([self::row('a'), self::row('b')], [
            self::action('delete', null),
        ]));
    }

    public function testDeleteKeepsTheSuggestionsUnlessAsked(): void
    {
        [$rows] = $this->simulate([
            self::row('a'),
            self::row('b', status: Attribute::STATUS_REVIEW_PENDING),
        ], [
            self::action('delete', null),
        ]);
        $this->assertSame(['b'], array_column($rows[self::ASSET][$this->definition->getId()], 'value'));

        [$rows] = $this->simulate([
            self::row('a'),
            self::row('b', status: Attribute::STATUS_REVIEW_PENDING),
        ], [
            self::action('delete', null, ['status' => 'review_pending']),
        ]);
        $this->assertSame(['a'], array_column($rows[self::ASSET][$this->definition->getId()], 'value'));
    }

    public function testDeleteById(): void
    {
        $this->assertSame(['' => 1], $this->counts([
            self::row('a', id: 'attr-1'),
            self::row('b', id: 'attr-2'),
        ], [
            self::action('delete', null, ['id' => 'attr-1']),
        ]));
    }

    public function testDeleteByIdsWhateverTheStatus(): void
    {
        [$rows] = $this->simulate([
            self::row('a', id: 'attr-1'),
            self::row('b', id: 'attr-2', status: Attribute::STATUS_REVIEW_PENDING),
            self::row('c', id: 'attr-3'),
        ], [
            self::action('delete', null, ['ids' => ['attr-1', 'attr-2']]),
        ]);

        $this->assertSame(['c'], array_column($rows[self::ASSET][$this->definition->getId()], 'value'));
    }

    public function testDeleteByValues(): void
    {
        $this->assertSame(['' => 1], $this->counts([self::row('a'), self::row('b'), self::row('c')], [
            self::action('delete', [' a ', 'c', 'unknown']),
        ]));
    }

    public function testDeleteByEmptyValuesRemovesNothing(): void
    {
        $this->assertSame(['' => 2], $this->counts([self::row('a'), self::row('b')], [
            self::action('delete', ['', ' ']),
        ]));
    }

    public function testDeleteByOrigin(): void
    {
        $this->assertSame(['' => 1], $this->counts([
            self::row('a', origin: Attribute::ORIGIN_MACHINE),
            self::row('b', origin: Attribute::ORIGIN_HUMAN),
        ], [
            self::action('delete', null, ['origin' => 'machine']),
        ]));
    }

    public function testDeleteByVendorAndContext(): void
    {
        $rows = [
            self::row('a', originVendor: 'ai', originVendorContext: 'v1'),
            self::row('b', originVendor: 'ai', originVendorContext: 'v2'),
            self::row('c', originVendor: 'other', originVendorContext: 'v1'),
        ];

        $this->assertSame(['' => 1], $this->counts($rows, [
            self::action('delete', null, ['originVendor' => 'ai']),
        ]));
        $this->assertSame(['' => 2], $this->counts($rows, [
            self::action('delete', null, ['originVendor' => 'ai', 'originVendorContext' => 'v2']),
        ]));
    }

    public function testTheActionsAreAppliedInTheirOrder(): void
    {
        $this->assertSame(['' => 2], $this->counts([self::row('a'), self::row('b')], [
            self::action('delete', ['a']),
            self::action('add', 'c'),
            self::action('add', 'a'),
            self::action('delete', ['b']),
        ]));
    }

    public function testAnActionOnlyTouchesItsAssets(): void
    {
        [$rows, $touched] = $this->simulate([self::row('a')], [
            self::action('add', 'b', ['assets' => [self::OTHER_ASSET]]),
        ]);

        $this->assertSame([self::OTHER_ASSET], array_keys($touched));
        $this->assertCount(1, $rows[self::ASSET][$this->definition->getId()]);
        $this->assertCount(1, $rows[self::OTHER_ASSET][$this->definition->getId()]);
    }

    public function testASingleValuedDefinitionIsLeftOut(): void
    {
        $this->definition->setMultiple(false);

        [, $touched] = $this->simulate([self::row('a')], [self::action('delete', null)]);

        $this->assertSame([], $touched);
    }

    public function testCountErrors(): void
    {
        $definition = $this->definition();
        $definition->setName('Keywords');
        $definition->setMinEntries(2);
        $definition->setMaxEntries(3);

        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, ['' => 2]));
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, ['' => 3]));
        $this->assertSame(['Attribute "Keywords" accepts 3 values at most'], AttributeEntriesValidator::getCountErrors($definition, ['' => 4]));
        $this->assertSame(['Attribute "Keywords" needs at least 2 values'], AttributeEntriesValidator::getCountErrors($definition, ['' => 1]));
        $this->assertSame(['Attribute "Keywords" is required: it needs at least 2 values'], AttributeEntriesValidator::getCountErrors($definition, []));
        $this->assertSame(['Attribute "Keywords" is required: it needs at least 2 values'], AttributeEntriesValidator::getCountErrors($definition, ['' => 0]));
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, [], checkMin: false));
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, ['' => 4], checkMax: false));

        // Per locale: one filled locale is enough, every filled one reaches the minimum
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, ['fr' => 2, 'en' => 0]));
        $this->assertSame(
            ['Attribute "Keywords" (en) accepts 3 values at most', 'Attribute "Keywords" (fr) needs at least 2 values'],
            AttributeEntriesValidator::getCountErrors($definition, ['fr' => 1, 'en' => 4]),
        );

        $definition->setMinEntries(1);
        $definition->setMaxEntries(1);
        $this->assertSame(['Attribute "Keywords" accepts 1 value at most'], AttributeEntriesValidator::getCountErrors($definition, ['' => 2]));
        $this->assertSame(['Attribute "Keywords" is required: it needs at least 1 value'], AttributeEntriesValidator::getCountErrors($definition, []));

        $definition->setMinEntries(0);
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, []));

        $definition->setMinEntries(2);
        $definition->setAllowInvalid(true);
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, ['' => 5]), 'never refused when invalid values are allowed');

        $definition->setAllowInvalid(false);
        $definition->setMultiple(false);
        $this->assertSame([], AttributeEntriesValidator::getCountErrors($definition, []), 'the bounds have no meaning on a single value');
    }

    /**
     * @param list<EntryRow>             $rows    the values of the asset
     * @param list<AttributeActionInput> $actions
     *
     * @return array<string, int>
     */
    private function counts(array $rows, array $actions): array
    {
        [$result] = $this->simulate($rows, $actions);

        return BatchEntriesSimulator::countByLocale($result[self::ASSET][$this->definition->getId()] ?? []);
    }

    /**
     * @param list<EntryRow>             $rows
     * @param list<AttributeActionInput> $actions
     *
     * @return array{0: array<string, array<string, list<EntryRow>>>, 1: array<string, array<string, true>>}
     */
    private function simulate(array $rows, array $actions): array
    {
        $definitionId = $this->definition->getId();

        return $this->simulator->simulate(
            [
                self::ASSET => [$definitionId => $rows],
                self::OTHER_ASSET => [$definitionId => []],
            ],
            array_map(fn (AttributeActionInput $action): array => [$action, $this->definition], $actions),
            [
                self::ASSET => $this->asset(),
                self::OTHER_ASSET => $this->asset(),
            ],
            [self::ASSET],
        );
    }

    private function asset(): Asset
    {
        $asset = $this->createStub(Asset::class);
        $asset->method('getWorkspaceId')->willReturn($this->workspace->getId());
        $asset->method('isStory')->willReturn(false);

        return $asset;
    }

    private function definition(): AttributeDefinition
    {
        $definition = new AttributeDefinition();
        $definition->setWorkspace($this->workspace);
        $definition->setName('Keywords');
        $definition->setType('keyword');
        $definition->setMultiple(true);

        return $definition;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function action(string $name, mixed $value, array $options = []): AttributeActionInput
    {
        $action = new AttributeActionInput();
        $action->action = $name;
        $action->value = $value;
        foreach ($options as $property => $option) {
            $action->{$property} = $option;
        }

        return $action;
    }

    /**
     * @return EntryRow
     */
    private static function row(
        string $value,
        ?string $id = null,
        ?string $locale = null,
        int $status = Attribute::STATUS_VALID,
        int $origin = Attribute::ORIGIN_HUMAN,
        ?string $originVendor = null,
        ?string $originVendorContext = null,
    ): array {
        return [
            'id' => $id ?? uniqid('attr-'),
            'locale' => $locale,
            'value' => $value,
            'origin' => $origin,
            'originVendor' => $originVendor,
            'originVendorContext' => $originVendorContext,
            'status' => $status,
        ];
    }
}
