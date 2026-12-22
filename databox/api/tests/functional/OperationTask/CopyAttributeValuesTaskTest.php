<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\ESBundle\Message\ESIndex;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\OperationTaskPusher;
use App\OperationTask\OperationTaskRegistry;
use App\OperationTask\RunContext;
use App\OperationTask\Task\CopyAttributeValuesTask;
use App\Service\Asset\Attribute\AttributeValuesCopier;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use App\Tests\Functional\InterceptedTransports;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Copy of the values of an attribute definition to its duplicate (copy_attribute_values).
 */
final class CopyAttributeValuesTaskTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private const string ORIGIN_USER = 'd7a51db5-1f2c-4e4d-9a65-6f3f7d6c1b1e';

    public function testCopiesEveryFieldOfAValue(): void
    {
        [$source, $target] = $this->createDefinitions();
        $asset = $this->createAsset();
        $annotations = [['type' => 'rect', 'x' => 0.1, 'y' => 0.25, 'w' => 0.5, 'h' => 0.5, 'label' => 'Été "1"']];
        $value = $this->addValue($asset, $source, 'Zoé', static function (Attribute $a) use ($annotations): void {
            $a->setLocale('fr');
            $a->setPosition(4);
            $a->setInvalid(true);
            $a->setLocked(true);
            $a->setOrigin(Attribute::ORIGIN_MACHINE);
            $a->setOriginVendor('vendor');
            $a->setOriginVendorContext('provider:model');
            $a->setOriginUserId(self::ORIGIN_USER);
            $a->setConfidence(0.42);
            $a->setAssetAnnotations($annotations);
            $a->setEmbedding(['m' => 'model', 'v' => [0.1, 0.2]]);
            $a->setCreatedAt(new \DateTimeImmutable('2020-01-01'));
            $a->setUpdatedAt(new \DateTimeImmutable('2020-01-01'));
        });

        $task = $this->runTask($source, $target);

        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus(), (string) $task->getOutput());
        $this->assertSame(1, $task->getItemTotal());
        $this->assertSame(1, $task->getProgress());
        $this->assertStringContainsString('Copied 1 value(s) of 1 asset(s), 0 asset(s) skipped', $task->getOutput());

        [$copy] = $this->getValues($target);
        $this->assertNotSame($value->getId(), $copy->getId());
        $this->assertSame($asset->getId(), $copy->getAsset()->getId());
        $this->assertSame('Zoé', $copy->getValue());
        $this->assertSame('fr', $copy->getLocale());
        $this->assertSame(4, $copy->getPosition());
        $this->assertTrue($copy->isInvalid());
        $this->assertTrue($copy->isLocked());
        $this->assertSame(Attribute::ORIGIN_MACHINE, $copy->getOrigin());
        $this->assertSame('vendor', $copy->getOriginVendor());
        $this->assertSame('provider:model', $copy->getOriginVendorContext());
        $this->assertSame(self::ORIGIN_USER, $copy->getOriginUserId());
        $this->assertSame(0.42, $copy->getConfidence());
        $this->assertSame($annotations, $copy->getAssetAnnotations());
        $this->assertNull($copy->getEmbedding(), 'the face signature is not copied');
        $this->assertGreaterThan(new \DateTimeImmutable('-1 hour'), $copy->getCreatedAt());
        $this->assertGreaterThan(new \DateTimeImmutable('-1 hour'), $copy->getUpdatedAt());

        // The original is unchanged
        $originals = $this->getValues($source);
        $this->assertSame([$value->getId()], array_map(static fn (Attribute $a): string => $a->getId(), $originals));
        $this->assertSame(['m' => 'model', 'v' => [0.1, 0.2]], $originals[0]->getEmbedding());
    }

    public function testCopiesTheValuesWithTheirDefaults(): void
    {
        [$source, $target] = $this->createDefinitions(['type' => NumberAttributeType::NAME]);
        $this->addValue($this->createAsset(), $source, '12');

        $this->runTask($source, $target);

        [$copy] = $this->getValues($target);
        $this->assertSame('12', $copy->getValue());
        $this->assertNull($copy->getLocale());
        $this->assertFalse($copy->isInvalid());
        $this->assertFalse($copy->isLocked());
        $this->assertNull($copy->getOriginUserId());
        $this->assertNull($copy->getAssetAnnotations());
        $this->assertSame(1.0, $copy->getConfidence());
    }

    public function testCopiesMultipleTranslatedAndSuggestedValues(): void
    {
        [$source, $target] = $this->createDefinitions(['multiple' => true, 'translatable' => true]);
        $asset = $this->createAsset();
        $other = $this->createAsset();
        $expected = [
            [$asset->getId(), 'fr', 0, 'un', Attribute::STATUS_VALID],
            [$asset->getId(), 'fr', 1, 'deux', Attribute::STATUS_VALID],
            [$asset->getId(), 'en', 0, 'one', Attribute::STATUS_VALID],
            [$asset->getId(), 'en', 1, 'two', Attribute::STATUS_REVIEW_PENDING],
            [$other->getId(), 'en', 0, 'three', Attribute::STATUS_DECLINED],
        ];
        foreach ($expected as [$assetId, $locale, $position, $value, $status]) {
            $this->addValue($assetId === $asset->getId() ? $asset : $other, $source, $value, static function (Attribute $a) use ($locale, $position, $status): void {
                $a->setLocale($locale);
                $a->setPosition($position);
                $a->setStatus($status);
            });
        }

        $task = $this->runTask($source, $target);

        $this->assertStringContainsString('Copied 5 value(s) of 2 asset(s), 0 asset(s) skipped', $task->getOutput());
        $this->assertEqualsCanonicalizing($expected, array_map(static fn (Attribute $a): array => [
            $a->getAsset()->getId(),
            $a->getLocale(),
            $a->getPosition(),
            $a->getValue(),
            $a->getStatus(),
        ], $this->getValues($target)));
    }

    public function testCopiesEntityValues(): void
    {
        $list = $this->createEntityList(['name' => 'Colors']);
        $red = $this->createEntity($list, 'Red');
        [$source, $target] = $this->createDefinitions(['type' => EntityAttributeType::NAME, 'list' => $list]);
        $this->addValue($this->createAsset(), $source, $red->getId());

        $this->assertSame(OperationTask::STATUS_COMPLETED, $this->runTask($source, $target)->getStatus());
        $this->assertSame([$red->getId()], $this->getRawValues($target));
    }

    public function testSkipsTheAssetsAlreadyFilled(): void
    {
        [$source, $target] = $this->createDefinitions(['multiple' => true]);
        $empty = $this->createAsset();
        $filled = $this->createAsset();
        $suggested = $this->createAsset();
        foreach ([$empty, $filled, $suggested] as $asset) {
            $this->addValue($asset, $source, 'original');
        }
        $this->addValue($filled, $target, 'typed');
        $this->addValue($suggested, $target, 'suggestion', static fn (Attribute $a) => $a->setStatus(Attribute::STATUS_DECLINED));
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');

        $task = $this->runTask($source, $target);

        $this->assertSame(3, $task->getProgress());
        $this->assertStringContainsString('Copied 1 value(s) of 1 asset(s), 2 asset(s) skipped', $task->getOutput());
        $this->assertEqualsCanonicalizing(['original', 'typed', 'suggestion'], $this->getRawValues($target));
        $this->assertSame([$empty->getId()], $this->getIndexedAssetIds($queue), 'only the assets filled are indexed again');

        // Run again: nothing left to copy
        $queue->reset();
        $task = $this->runTask($source, $target);
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertStringContainsString('Copied 0 value(s) of 0 asset(s), 3 asset(s) skipped', $task->getOutput());
        $this->assertCount(3, $this->getValues($target));
        $this->assertSame([], $this->getIndexedAssetIds($queue));
    }

    public function testCopiesMoreAssetsThanABatch(): void
    {
        [$source, $target] = $this->createDefinitions(['multiple' => true]);
        $assetIds = $expected = [];
        for ($i = 0; $i < 5; ++$i) {
            $asset = $this->createAsset();
            $assetIds[] = $asset->getId();
            foreach (['a', 'b', 'c'] as $position => $letter) {
                $this->addValue($asset, $source, $expected[] = $letter.$i, static fn (Attribute $a) => $a->setPosition($position));
            }
        }
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');

        $em = self::getEntityManager();
        $task = $this->createTask($source, $target);
        $output = new BufferedOutput();
        new AttributeValuesCopier($em, self::getService(SearchIndexer::class), batchSize: 2)->copy(
            $source,
            $target,
            new RunContext($task, $em, self::getService(OperationTaskPusher::class), $output, new NullOutput()),
        );

        $this->assertEqualsCanonicalizing($expected, $this->getRawValues($target));
        $this->assertEqualsCanonicalizing($assetIds, $this->getIndexedAssetIds($queue));
        $this->assertCount(3, $queue->getSent(), 'one indexation per batch');
        $task = $em->find(OperationTask::class, $task->getId());
        $this->assertSame(5, $task->getItemTotal());
        $this->assertSame(5, $task->getProgress());
        $this->assertStringContainsString('Copied 15 value(s) of 5 asset(s)', $task->getOutput());
    }

    public function testADefinitionWithoutValue(): void
    {
        [$source, $target] = $this->createDefinitions();

        $task = $this->runTask($source, $target);

        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertStringContainsString('Copied 0 value(s) of 0 asset(s)', $task->getOutput());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidPayloads(): iterable
    {
        yield 'empty' => [[], 'sourceDefinitionId is required'];
        yield 'no source' => [['targetDefinitionId' => 'b'], 'sourceDefinitionId is required'];
        yield 'no target' => [['sourceDefinitionId' => 'a'], 'targetDefinitionId is required'];
        yield 'same definition' => [['sourceDefinitionId' => 'a', 'targetDefinitionId' => 'a'], 'must be different'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('getInvalidPayloads')]
    public function testAnInvalidPayloadIsABadRequest(array $payload, string $message): void
    {
        self::bootKernel();

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage($message);

        self::getService(OperationTaskRegistry::class)->getTask(CopyAttributeValuesTask::NAME)->validate($payload);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function getIncompatibleOptions(): iterable
    {
        yield 'type' => [['type' => NumberAttributeType::NAME], 'the same type'];
        yield 'multiple' => [['multiple' => true], 'the same "multiple" option'];
        yield 'translatable' => [['translatable' => true], 'the same "translatable" option'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('getIncompatibleOptions')]
    public function testIncompatibleDefinitionsFailTheTask(array $options, string $message): void
    {
        $source = $this->createAttributeDefinition(['name' => 'Source']);
        $target = $this->createAttributeDefinition(['name' => 'Target', ...$options]);

        $this->assertCopyFails($source, $target, $message);
    }

    public function testDefinitionsOfTwoEntityListsFailTheTask(): void
    {
        [$source, $target] = array_map(fn (string $name): AttributeDefinition => $this->createAttributeDefinition([
            'name' => $name,
            'type' => EntityAttributeType::NAME,
            'list' => $this->createEntityList(['name' => $name]),
        ]), ['Source', 'Target']);

        $this->assertCopyFails($source, $target, 'the same entity list');
    }

    public function testDefinitionsOfTwoWorkspacesFailTheTask(): void
    {
        $source = $this->createAttributeDefinition(['name' => 'Source']);
        $workspace = $this->createOtherWorkspace();
        $target = $this->createAttributeDefinition([
            'name' => 'Target',
            'workspace' => $workspace,
            'policy' => $this->createAttributePolicy(['name' => 'Other', 'workspace' => $workspace]),
        ]);

        $this->assertCopyFails($source, $target, 'the same workspace');
    }

    private function assertCopyFails(AttributeDefinition $source, AttributeDefinition $target, string $message): void
    {
        $this->addValue($this->createAsset(), $source, '1');

        $task = $this->runTask($source, $target);

        $this->assertSame(OperationTask::STATUS_FAILED, $task->getStatus());
        $this->assertStringContainsString($message, $task->getOutput());
        $this->assertSame([], $this->getValues($target));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{AttributeDefinition, AttributeDefinition}
     */
    private function createDefinitions(array $options = []): array
    {
        return [
            $this->createAttributeDefinition(['name' => 'Source', ...$options]),
            $this->createAttributeDefinition(['name' => 'Target', ...$options]),
        ];
    }

    /**
     * @param (\Closure(Attribute): mixed)|null $configure
     */
    private function addValue(Asset $asset, AttributeDefinition $definition, string $value, ?\Closure $configure = null): Attribute
    {
        $attribute = new Attribute();
        $attribute->setAsset($asset);
        $attribute->setDefinition($definition);
        $attribute->setOrigin(Attribute::ORIGIN_HUMAN);
        $attribute->setValue($value);
        if (null !== $configure) {
            $configure($attribute);
        }

        $em = self::getEntityManager();
        $em->persist($attribute);
        $em->flush();

        return $attribute;
    }

    private function createTask(AttributeDefinition $source, AttributeDefinition $target): OperationTask
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId('custom_owner');
        $task->setTask(CopyAttributeValuesTask::NAME);
        $task->setPayload(['sourceDefinitionId' => $source->getId(), 'targetDefinitionId' => $target->getId()]);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function runTask(AttributeDefinition $source, AttributeDefinition $target): OperationTask
    {
        $task = $this->createTask($source, $target);
        self::getService(OperationTaskManager::class)->handleTask($task);

        return self::getEntityManager()->find(OperationTask::class, $task->getId());
    }

    /**
     * @return Attribute[]
     */
    private function getValues(AttributeDefinition $definition): array
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->getRepository(Attribute::class)->findBy(['definition' => $definition->getId()]);
    }

    /**
     * @return array<string|null>
     */
    private function getRawValues(AttributeDefinition $definition): array
    {
        return array_map(static fn (Attribute $a): ?string => $a->getValue(), $this->getValues($definition));
    }

    /**
     * @return string[]
     */
    private function getIndexedAssetIds(InterceptedTransports $queue): array
    {
        $ids = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ESIndex) {
                $ids = [...$ids, ...array_merge(...array_values($message->getObjects()[Asset::class] ?? []))];
            }
        }

        return $ids;
    }
}
