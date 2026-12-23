<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Attribute;

use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\AttributeEntriesValidator;
use App\Attribute\BatchEntriesSimulator;
use App\Attribute\Type\NumberAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The limits of an attribute definition (length, value, number of values) applied to the
 * writes of a user: batch updates and /attributes.
 */
final class AttributeLimitsTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private Workspace $workspace;
    private Asset $asset;
    private AttributeDefinition $keywords;

    /**
     * An asset of USER with the "Keywords" a, b and c, the attribute accepting 2 to 4 values.
     */
    private function setUpScene(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace();
        $this->addUserOnWorkspace(self::USER, $this->workspace->getId());

        $this->keywords = $this->createLimitedDefinition('Keywords', static function (AttributeDefinition $d): void {
            $d->setMultiple(true);
            $d->setMinEntries(2);
            $d->setMaxEntries(4);
        });
        $this->asset = $this->createAssetWith($this->keywords, ['a', 'b', 'c']);
    }

    /**
     * @param \Closure(AttributeDefinition): void $configure
     */
    private function createLimitedDefinition(string $name, \Closure $configure, string $type = 'text'): AttributeDefinition
    {
        $definition = $this->createAttributeDefinition(['name' => $name, 'type' => $type, 'no_flush' => true]);
        $configure($definition);
        self::getEntityManager()->flush();

        return $definition;
    }

    /**
     * @param list<string>         $values
     * @param array<string, mixed> $options
     */
    private function createAssetWith(AttributeDefinition $definition, array $values, array $options = []): Asset
    {
        return $this->createAsset([
            'ownerId' => self::USER,
            'attributes' => array_map(static fn (string $value, int $position): array => [
                'definition' => $definition,
                'value' => $value,
                'position' => $position,
                'origin' => Attribute::ORIGIN_HUMAN,
                ...$options,
            ], $values, array_keys($values)),
        ]);
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    private function batch(array $actions, ?Asset $asset = null): ResponseInterface
    {
        return $this->api('POST', '/assets/'.($asset ?? $this->asset)->getId().'/attributes', self::USER, ['actions' => $actions]);
    }

    /**
     * @return list<string>
     */
    private function getValues(AttributeDefinition $definition, ?Asset $asset = null, int $status = Attribute::STATUS_VALID): array
    {
        $em = self::getEntityManager();
        $em->clear();

        return array_map(
            static fn (Attribute $a): string => (string) $a->getValue(),
            $em->getRepository(Attribute::class)->findBy([
                'asset' => ($asset ?? $this->asset)->getId(),
                'definition' => $definition->getId(),
                'status' => $status,
            ], ['position' => 'ASC']),
        );
    }

    private function assertRefused(ResponseInterface $response, string $message): void
    {
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString($message, $response->toArray(false)['detail']);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string|null, list<string>}>
     */
    public static function getEntriesBatches(): iterable
    {
        $tooMany = 'Attribute "Keywords" accepts 4 values at most (1 asset)';
        $tooFew = 'Attribute "Keywords" needs at least 2 values (1 asset)';
        $required = 'Attribute "Keywords" is required: it needs at least 2 values (1 asset)';

        yield 'add up to the maximum' => [[['action' => 'add', 'value' => 'd']], null, ['a', 'b', 'c', 'd']];
        yield 'add beyond the maximum' => [[['action' => 'add', 'value' => 'd'], ['action' => 'add', 'value' => 'e']], $tooMany, ['a', 'b', 'c']];
        yield 'add of a value the asset has' => [[['action' => 'add', 'value' => 'd'], ['action' => 'add', 'value' => 'a']], null, ['a', 'b', 'c', 'd']];
        yield 'set beyond the maximum' => [[['action' => 'set', 'value' => ['v', 'w', 'x', 'y', 'z']]], $tooMany, ['a', 'b', 'c']];
        yield 'set below the minimum' => [[['action' => 'set', 'value' => ['x']]], $tooFew, ['a', 'b', 'c']];
        yield 'set of no value' => [[['action' => 'set', 'value' => []]], $required, ['a', 'b', 'c']];
        yield 'set within the bounds' => [[['action' => 'set', 'value' => ['x', 'y']]], null, ['x', 'y']];
        yield 'delete down to the minimum' => [[['action' => 'delete', 'value' => ['a']]], null, ['b', 'c']];
        yield 'delete below the minimum' => [[['action' => 'delete', 'value' => ['a', 'b']]], $tooFew, ['a', 'b', 'c']];
        yield 'delete of every value' => [[['action' => 'delete']], $required, ['a', 'b', 'c']];
        // The final state is judged, not each action
        yield 'delete then add' => [[['action' => 'delete'], ['action' => 'add', 'value' => 'x'], ['action' => 'add', 'value' => 'y']], null, ['x', 'y']];
        yield 'add then delete' => [[['action' => 'add', 'value' => 'd'], ['action' => 'add', 'value' => 'e'], ['action' => 'delete', 'value' => ['a']]], null, ['b', 'c', 'd', 'e']];
        yield 'suggestions are no values' => [[
            ['action' => 'add', 'value' => 'd'],
            ['action' => 'add', 'value' => 'e', 'status' => 'review_pending'],
            ['action' => 'add', 'value' => 'f', 'status' => 'review_pending'],
        ], null, ['a', 'b', 'c', 'd']];
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param list<string>               $expectedValues
     */
    #[DataProvider('getEntriesBatches')]
    public function testABatchIsRefusedWhenItLeavesAnAssetOutOfTheBounds(array $actions, ?string $expectedError, array $expectedValues): void
    {
        $this->setUpScene();
        $actions = array_map(fn (array $action): array => ['definitionId' => $this->keywords->getId(), ...$action], $actions);

        $input = self::createBatchInput($actions);
        [, $simulated] = self::getService(AttributeEntriesValidator::class)->simulateBatch(
            $this->workspace->getId(),
            [$this->asset->getId() => $this->asset],
            [$this->asset->getId()],
            $input,
        );

        $response = $this->batch($actions);

        if (null === $expectedError) {
            $this->assertResponseIsSuccessful();
        } else {
            $this->assertRefused($response, $expectedError);
        }
        $this->assertEqualsCanonicalizing($expectedValues, $this->getValues($this->keywords));

        if (null === $expectedError) {
            // The count the check relies on is the one the write ends with
            $this->assertSame(
                ['' => count($expectedValues)],
                BatchEntriesSimulator::countByLocale($simulated[$this->asset->getId()][$this->keywords->getId()] ?? []),
            );
        }
    }

    public function testABatchRemovingAValueByIdIsCheckedToo(): void
    {
        $this->setUpScene();
        $ids = array_map(
            static fn (Attribute $a): string => $a->getId(),
            self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $this->asset->getId()]),
        );

        $this->batch([['definitionId' => $this->keywords->getId(), 'id' => $ids[0], 'action' => 'delete']]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $this->getValues($this->keywords));

        $this->assertRefused(
            $this->batch([['definitionId' => $this->keywords->getId(), 'ids' => [$ids[1]], 'action' => 'delete']]),
            'Attribute "Keywords" needs at least 2 values (1 asset)',
        );
        $this->assertRefused(
            $this->batch([['id' => $ids[1], 'action' => 'set', 'value' => '']]),
            'Attribute "Keywords" needs at least 2 values (1 asset)',
        );
        $this->assertCount(2, $this->getValues($this->keywords));
    }

    public function testOnlyTheAttributesOfTheBatchAreChecked(): void
    {
        $this->setUpScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $empty = $this->createAsset(['ownerId' => self::USER]);

        // "Keywords" is required, yet a batch on another attribute leaves it alone
        $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => 'A title']], $empty);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['A title'], $this->getValues($title, $empty));

        // Filling it has to reach the minimum
        $this->assertRefused(
            $this->batch([['definitionId' => $this->keywords->getId(), 'action' => 'add', 'value' => 'x']], $empty),
            'Attribute "Keywords" needs at least 2 values (1 asset)',
        );
    }

    public function testEachLocaleHasItsOwnCount(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace();
        $this->addUserOnWorkspace(self::USER, $this->workspace->getId());
        $tags = $this->createLimitedDefinition('Tags', static function (AttributeDefinition $d): void {
            $d->setMultiple(true);
            $d->setTranslatable(true);
            $d->setMinEntries(1);
            $d->setMaxEntries(2);
        });
        $asset = $this->createAsset(['ownerId' => self::USER]);

        $this->batch([
            ['definitionId' => $tags->getId(), 'action' => 'set', 'value' => ['un', 'deux'], 'locale' => 'fr'],
            ['definitionId' => $tags->getId(), 'action' => 'add', 'value' => 'one', 'locale' => 'en'],
            ['definitionId' => $tags->getId(), 'action' => 'add', 'value' => 'two', 'locale' => 'en'],
        ], $asset);
        $this->assertResponseIsSuccessful();
        $this->assertCount(4, $this->getValues($tags, $asset));

        $this->assertRefused(
            $this->batch([['definitionId' => $tags->getId(), 'action' => 'add', 'value' => 'trois', 'locale' => 'fr']], $asset),
            'Attribute "Tags" (fr) accepts 2 values at most (1 asset)',
        );

        // One locale may be emptied as long as another one is filled
        $this->batch([['definitionId' => $tags->getId(), 'action' => 'delete', 'value' => ['one', 'two']]], $asset);
        $this->assertResponseIsSuccessful();
        $this->assertEqualsCanonicalizing(['un', 'deux'], $this->getValues($tags, $asset));

        $this->assertRefused(
            $this->batch([['definitionId' => $tags->getId(), 'action' => 'delete', 'value' => ['un', 'deux']]], $asset),
            'Attribute "Tags" is required: it needs at least 1 value (1 asset)',
        );
    }

    public function testABatchOnSeveralAssetsGroupsTheErrors(): void
    {
        $this->setUpScene();
        $second = $this->createAssetWith($this->keywords, ['a', 'b', 'c', 'd']);
        $third = $this->createAssetWith($this->keywords, ['a', 'b']);

        $response = $this->api('POST', '/attributes/batch-update', self::USER, [
            'workspaceId' => $this->workspace->getId(),
            'assets' => [$this->asset->getId(), $second->getId(), $third->getId()],
            'actions' => [
                ['definitionId' => $this->keywords->getId(), 'action' => 'add', 'value' => 'x'],
                ['definitionId' => $this->keywords->getId(), 'action' => 'add', 'value' => 'y', 'assets' => [$this->asset->getId()]],
            ],
        ]);

        $this->assertRefused($response, 'Attribute "Keywords" accepts 4 values at most (2 assets)');
        // All or nothing
        $this->assertSame(['a', 'b'], $this->getValues($this->keywords, $third));

        $this->api('POST', '/attributes/batch-update', self::USER, [
            'workspaceId' => $this->workspace->getId(),
            'assets' => [$this->asset->getId(), $second->getId(), $third->getId()],
            'actions' => [
                ['definitionId' => $this->keywords->getId(), 'action' => 'add', 'value' => 'x', 'assets' => [$this->asset->getId(), $third->getId()]],
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertEqualsCanonicalizing(['a', 'b', 'x'], $this->getValues($this->keywords, $third));
        $this->assertEqualsCanonicalizing(['a', 'b', 'c', 'd'], $this->getValues($this->keywords, $second));
    }

    public function testTheNumberOfValuesIsFreeWhenInvalidValuesAreAllowed(): void
    {
        $this->setUpScene();
        $this->keywords->setAllowInvalid(true);
        $em = self::getEntityManager();
        $em->persist($this->keywords);
        $em->flush();

        $this->batch([['definitionId' => $this->keywords->getId(), 'action' => 'set', 'value' => ['1', '2', '3', '4', '5', '6']]]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(6, $this->getValues($this->keywords));

        $this->batch([['definitionId' => $this->keywords->getId(), 'action' => 'delete']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->getValues($this->keywords));
    }

    public function testAValueOutOfTheLengthLimitsIsRefused(): void
    {
        $this->setUpScene();
        $title = $this->createLimitedDefinition('Title', static function (AttributeDefinition $d): void {
            $d->setMinLength(3);
            $d->setMaxLength(10);
        });

        $this->assertRefused(
            $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => 'A title far too long']]),
            'This value is too long: 20 characters, 10 at most',
        );
        $this->assertRefused(
            $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => 'ab']]),
            'This value is too short: 2 characters, 3 at least',
        );
        $this->assertSame([], $this->getValues($title));

        // Characters, not bytes; surrounding spaces are not counted
        $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => '  Éléphants!  ']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['Éléphants!'], $this->getValues($title));
    }

    public function testEachValueOfAMultipleAttributeIsChecked(): void
    {
        $this->setUpScene();
        $this->keywords->setMaxLength(5);
        $em = self::getEntityManager();
        $em->persist($this->keywords);
        $em->flush();

        $this->assertRefused(
            $this->batch([['definitionId' => $this->keywords->getId(), 'action' => 'set', 'value' => ['short', 'far too long']]]),
            'This value is too long: 12 characters, 5 at most',
        );
        $this->assertRefused(
            $this->batch([['definitionId' => $this->keywords->getId(), 'action' => 'add', 'value' => 'far too long']]),
            'This value is too long: 12 characters, 5 at most',
        );
        $this->assertSame(['a', 'b', 'c'], $this->getValues($this->keywords));
    }

    public function testAValueOutOfTheValueLimitsIsRefused(): void
    {
        $this->setUpScene();
        $rating = $this->createLimitedDefinition('Rating', static function (AttributeDefinition $d): void {
            $d->setMinValue(1);
            $d->setMaxValue(5);
        }, NumberAttributeType::NAME);

        $this->assertRefused(
            $this->batch([['definitionId' => $rating->getId(), 'action' => 'set', 'value' => 5.5]]),
            'This value is too high: 5.5, 5 at most',
        );
        $this->assertRefused(
            $this->batch([['definitionId' => $rating->getId(), 'action' => 'set', 'value' => 0]]),
            'This value is too low: 0, 1 at least',
        );

        $this->batch([['definitionId' => $rating->getId(), 'action' => 'set', 'value' => 5]]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['5'], $this->getValues($rating));
    }

    public function testAValueOutOfTheLimitsIsKeptAsInvalidWhenInvalidValuesAreAllowed(): void
    {
        $this->setUpScene();
        $title = $this->createLimitedDefinition('Title', static function (AttributeDefinition $d): void {
            $d->setMaxLength(10);
            $d->setAllowInvalid(true);
        });

        $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => 'A title far too long']]);
        $this->assertResponseIsSuccessful();

        $em = self::getEntityManager();
        $em->clear();
        $attribute = $em->getRepository(Attribute::class)->findOneBy(['definition' => $title->getId()]);
        $this->assertSame('A title far too long', $attribute->getValue());
        $this->assertTrue($attribute->isInvalid());

        $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => 'Short']]);
        $this->assertResponseIsSuccessful();
        $em->clear();
        $this->assertFalse($em->getRepository(Attribute::class)->findOneBy(['definition' => $title->getId()])->isInvalid());
    }

    public function testAReplaceFlagsTheValuesItPutsOutOfTheLimits(): void
    {
        $this->setUpScene();
        $title = $this->createLimitedDefinition('Title', static function (AttributeDefinition $d): void {
            $d->setMaxLength(10);
        });
        $this->batch([['definitionId' => $title->getId(), 'action' => 'set', 'value' => 'A title']]);
        $this->assertResponseIsSuccessful();

        $this->batch([['definitionId' => $title->getId(), 'action' => 'replace', 'value' => 'title', 'replaceWith' => 'far longer title']]);
        $this->assertResponseIsSuccessful();

        $em = self::getEntityManager();
        $em->clear();
        $attribute = $em->getRepository(Attribute::class)->findOneBy(['definition' => $title->getId()]);
        $this->assertSame('A far longer title', $attribute->getValue());
        $this->assertTrue($attribute->isInvalid(), 'the replaced value is kept, flagged as invalid');

        $this->batch([['definitionId' => $title->getId(), 'action' => 'replace', 'value' => 'far longer ', 'replaceWith' => '']]);
        $this->assertResponseIsSuccessful();
        $em->clear();
        $attribute = $em->getRepository(Attribute::class)->findOneBy(['definition' => $title->getId()]);
        $this->assertSame('A title', $attribute->getValue());
        $this->assertFalse($attribute->isInvalid());
    }

    public function testPostingAValueBeyondTheMaximumIsRefused(): void
    {
        $this->setUpScene();
        $post = fn (string $value): ResponseInterface => $this->api('POST', '/attributes', self::USER, [
            'asset' => '/assets/'.$this->asset->getId(),
            'definitionId' => $this->keywords->getId(),
            'value' => $value,
        ]);

        $post('d');
        $this->assertResponseStatusCodeSame(201);

        $this->assertRefused($post('e'), 'Attribute "Keywords" accepts 4 values at most');
        $this->assertEqualsCanonicalizing(['a', 'b', 'c', 'd'], $this->getValues($this->keywords));
    }

    public function testRemovingAValueBelowTheMinimumIsRefused(): void
    {
        $this->setUpScene();
        $ids = array_map(
            static fn (Attribute $a): string => $a->getId(),
            self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $this->asset->getId()]),
        );

        $this->api('DELETE', '/attributes/'.$ids[0], self::USER);
        $this->assertResponseStatusCodeSame(204);

        $this->assertRefused($this->api('DELETE', '/attributes/'.$ids[1], self::USER), 'Attribute "Keywords" needs at least 2 values');
        $this->assertRefused(
            $this->api('PATCH', '/attributes/'.$ids[1], self::USER, ['value' => '']),
            'Attribute "Keywords" needs at least 2 values',
        );
        $this->assertCount(2, $this->getValues($this->keywords));
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    private static function createBatchInput(array $actions): AssetAttributeBatchUpdateInput
    {
        $input = new AssetAttributeBatchUpdateInput();
        $input->actions = array_map(static function (array $data): AttributeActionInput {
            $action = new AttributeActionInput();
            foreach ($data as $property => $value) {
                $action->{$property} = $value;
            }

            return $action;
        }, $actions);

        return $input;
    }
}
