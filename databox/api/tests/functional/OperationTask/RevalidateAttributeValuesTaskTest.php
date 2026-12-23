<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\ESBundle\Message\ESIndex;
use App\Attribute\AttributeValueChecker;
use App\Attribute\Type\NumberAttributeType;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\OperationTaskPusher;
use App\OperationTask\OperationTaskRegistry;
use App\OperationTask\RunContext;
use App\OperationTask\Task\RevalidateAttributeValuesTask;
use App\Service\Asset\Attribute\AttributeValuesRevalidator;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Check of the stored values of an attribute definition against its limits (revalidate_attribute_values).
 */
final class RevalidateAttributeValuesTaskTest extends AbstractDataboxTestCase
{
    public function testFlagsTheValuesOutOfTheLimitsAndRestoresTheOthers(): void
    {
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $tooLong = $this->addValue($this->createAsset(), $definition, 'A title far too long');
        $short = $this->addValue($this->createAsset(), $definition, 'Short');
        $restored = $this->addValue($this->createAsset(), $definition, 'Fine', invalid: true);
        $stillInvalid = $this->addValue($this->createAsset(), $definition, 'Still far too long', invalid: true);
        $suggestion = $this->addValue($this->createAsset(), $definition, 'A suggestion far too long', status: Attribute::STATUS_REVIEW_PENDING);
        $definition->setMaxLength(10);
        $this->flushDefinition($definition);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');

        $task = $this->runTask($definition);

        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus(), (string) $task->getOutput());
        $this->assertSame(5, $task->getItemTotal());
        $this->assertSame(5, $task->getProgress());
        $this->assertStringContainsString('Checked 5 value(s): 2 flagged as invalid, 1 no longer invalid.', $task->getOutput());
        $this->assertStringNotContainsString('out of bounds', $task->getOutput());

        $this->assertTrue($this->reload($tooLong)->isInvalid());
        $this->assertFalse($this->reload($short)->isInvalid());
        $this->assertFalse($this->reload($restored)->isInvalid());
        $this->assertTrue($this->reload($stillInvalid)->isInvalid());
        $this->assertTrue($this->reload($suggestion)->isInvalid());
        $this->assertSame('A title far too long', $this->reload($tooLong)->getValue(), 'the value is kept');

        // Only the assets with a changed value are indexed again
        $this->assertEqualsCanonicalizing(
            [$tooLong->getAsset()->getId(), $restored->getAsset()->getId(), $suggestion->getAsset()->getId()],
            $this->getIndexedAssetIds($queue),
        );
    }

    public function testNothingIsWrittenNorIndexedWhenEveryValueIsWithinTheLimits(): void
    {
        $definition = $this->createAttributeDefinition(['name' => 'Size', 'type' => NumberAttributeType::NAME]);
        $definition->setMinValue(1);
        $definition->setMaxValue(10);
        $this->flushDefinition($definition);
        $value = $this->addValue($this->createAsset(), $definition, '10');
        $updatedAt = $this->reload($value)->getUpdatedAt();
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');

        $task = $this->runTask($definition);

        $this->assertStringContainsString('Checked 1 value(s): 0 flagged as invalid, 0 no longer invalid.', $task->getOutput());
        $this->assertFalse($this->reload($value)->isInvalid());
        $this->assertEquals($updatedAt, $this->reload($value)->getUpdatedAt());
        $this->assertSame([], $this->getIndexedAssetIds($queue));
    }

    public function testChecksTheValueLimitsOfANumber(): void
    {
        $definition = $this->createAttributeDefinition(['name' => 'Size', 'type' => NumberAttributeType::NAME]);
        $low = $this->addValue($this->createAsset(), $definition, '0.5');
        $high = $this->addValue($this->createAsset(), $definition, '11');
        $fine = $this->addValue($this->createAsset(), $definition, '1');
        $notANumber = $this->addValue($this->createAsset(), $definition, 'abc');
        $definition->setMinValue(1);
        $definition->setMaxValue(10);
        $this->flushDefinition($definition);

        $task = $this->runTask($definition);

        $this->assertStringContainsString('Checked 4 value(s): 3 flagged as invalid', $task->getOutput());
        $this->assertTrue($this->reload($low)->isInvalid());
        $this->assertTrue($this->reload($high)->isInvalid());
        $this->assertFalse($this->reload($fine)->isInvalid());
        $this->assertTrue($this->reload($notANumber)->isInvalid(), 'the type is checked too');
    }

    public function testReportsTheFilledAssetsWithANumberOfValuesOutOfBounds(): void
    {
        $definition = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true, 'translatable' => true]);
        $tooFew = $this->createAsset();
        $this->addValue($tooFew, $definition, 'one', locale: 'fr');
        $tooMany = $this->createAsset();
        foreach (['a', 'b', 'c', 'd'] as $value) {
            $this->addValue($tooMany, $definition, $value, locale: 'en');
        }
        $fine = $this->createAsset();
        $this->addValue($fine, $definition, 'a', locale: 'fr');
        $this->addValue($fine, $definition, 'b', locale: 'fr');
        // A suggestion is no value yet
        $this->addValue($fine, $definition, 'c', locale: 'en', status: Attribute::STATUS_REVIEW_PENDING);
        $this->createAsset();
        $definition->setMinEntries(2);
        $definition->setMaxEntries(3);
        $this->flushDefinition($definition);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');

        $task = $this->runTask($definition);

        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus(), (string) $task->getOutput());
        $this->assertStringContainsString('2 filled asset(s) with a number of values out of bounds (the assets without any value are not counted).', $task->getOutput());
        $this->assertStringContainsString('Assets: ', $task->getOutput());
        $this->assertStringContainsString($tooFew->getId(), $task->getOutput());
        $this->assertStringContainsString($tooMany->getId(), $task->getOutput());
        $this->assertStringNotContainsString($fine->getId(), $task->getOutput());

        // The number of values flags none of them
        $this->assertStringContainsString('0 flagged as invalid', $task->getOutput());
        $this->assertSame([], $this->getIndexedAssetIds($queue));
    }

    public function testRevalidatesMoreAssetsThanABatch(): void
    {
        $definition = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $flaggedAssetIds = [];
        for ($i = 0; $i < 5; ++$i) {
            $asset = $this->createAsset();
            $this->addValue($asset, $definition, 'ok');
            if (0 === $i % 2) {
                $this->addValue($asset, $definition, 'far too long '.$i);
                $flaggedAssetIds[] = $asset->getId();
            }
        }
        $definition->setMaxLength(5);
        $this->flushDefinition($definition);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');

        $em = self::getEntityManager();
        $task = $this->createTask($definition);
        new AttributeValuesRevalidator($em, self::getService(SearchIndexer::class), self::getService(AttributeValueChecker::class), batchSize: 2)->revalidate(
            $definition,
            new RunContext($task, $em, self::getService(OperationTaskPusher::class), new BufferedOutput(), new NullOutput()),
        );

        $this->assertEqualsCanonicalizing($flaggedAssetIds, $this->getIndexedAssetIds($queue));
        $em->clear();
        $this->assertSame(3, $em->getRepository(Attribute::class)->count(['definition' => $definition->getId(), 'invalid' => true]));
        $this->assertSame(5, $em->getRepository(Attribute::class)->count(['definition' => $definition->getId(), 'invalid' => false]));
        $task = $em->find(OperationTask::class, $task->getId());
        $this->assertSame(5, $task->getItemTotal());
        $this->assertSame(5, $task->getProgress());
    }

    public function testLeavesTheOtherDefinitionsAlone(): void
    {
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $other = $this->createAttributeDefinition(['name' => 'Other']);
        $asset = $this->createAsset();
        $this->addValue($asset, $definition, 'far too long');
        $otherValue = $this->addValue($asset, $other, 'far too long as well', invalid: true);
        $definition->setMaxLength(5);
        $this->flushDefinition($definition);

        $this->runTask($definition);

        $this->assertTrue($this->reload($otherValue)->isInvalid());
    }

    public function testThePayloadIsValidated(): void
    {
        $task = self::getService(OperationTaskRegistry::class)->getTask(RevalidateAttributeValuesTask::NAME);

        $task->validate(['definitionId' => 'd1']);
        // What the task catalog of the client sends along
        $task->validate(['definitionId' => 'd1', 'workspaceId' => 'w1']);

        $this->expectException(BadRequestHttpException::class);
        $task->validate(['workspaceId' => 'w1']);
    }

    public function testAnUnknownDefinitionFailsTheTask(): void
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId('custom_owner');
        $task->setTask(RevalidateAttributeValuesTask::NAME);
        $task->setPayload(['definitionId' => '9b2a7f5e-0000-4000-8000-000000000000']);
        $em->persist($task);
        $em->flush();

        self::getService(OperationTaskManager::class)->handleTask($task);

        $this->assertSame(OperationTask::STATUS_FAILED, $em->find(OperationTask::class, $task->getId())->getStatus());
    }

    private function addValue(
        Asset $asset,
        AttributeDefinition $definition,
        string $value,
        bool $invalid = false,
        ?string $locale = null,
        int $status = Attribute::STATUS_VALID,
    ): Attribute {
        $attribute = new Attribute();
        $attribute->setAsset($asset);
        $attribute->setDefinition($definition);
        $attribute->setOrigin(Attribute::ORIGIN_HUMAN);
        $attribute->setValue($value);
        $attribute->setInvalid($invalid);
        $attribute->setLocale($locale);
        $attribute->setStatus($status);

        $em = self::getEntityManager();
        $em->persist($attribute);
        $em->flush();

        return $attribute;
    }

    private function flushDefinition(AttributeDefinition $definition): void
    {
        // AttributeDefinition is tracked with DEFERRED_EXPLICIT: persist() is required
        $em = self::getEntityManager();
        $em->persist($definition);
        $em->flush();
    }

    private function createTask(AttributeDefinition $definition): OperationTask
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId('custom_owner');
        $task->setTask(RevalidateAttributeValuesTask::NAME);
        $task->setPayload(['definitionId' => $definition->getId()]);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function runTask(AttributeDefinition $definition): OperationTask
    {
        $task = $this->createTask($definition);
        self::getService(OperationTaskManager::class)->handleTask($task);

        return self::getEntityManager()->find(OperationTask::class, $task->getId());
    }

    private function reload(Attribute $attribute): Attribute
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(Attribute::class, $attribute->getId());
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
