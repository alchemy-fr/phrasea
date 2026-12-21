<?php

declare(strict_types=1);

namespace App\Tests\Functional\AttributeVersion;

use App\Command\PurgeAttributeVersionsCommand;
use App\Entity\Core\AttributeVersion;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The settings of the attribute history of a workspace, and the deletion of the versions.
 */
final class AttributeHistorySettingsTest extends AbstractDataboxTestCase
{
    use AttributeVersionTestTrait;

    public function testTheHistoryIsEnabledWithoutLimitByDefault(): void
    {
        $workspace = $this->createScene();

        $data = $this->api('GET', '/workspaces/'.$workspace->getId())->toArray();

        $this->assertTrue($data['attributeHistoryEnabled']);
        $this->assertSame(0, $data['attributeHistoryRetentionDelay']);
    }

    public function testTheRetentionDelayIsWritten(): void
    {
        $workspace = $this->createScene();
        $workspace = self::getEntityManager()->find(Workspace::class, $workspace->getId());
        $workspace->setOwnerId(self::USER);
        self::getEntityManager()->flush();

        $data = $this->api('PATCH', '/workspaces/'.$workspace->getId(), self::USER, ['attributeHistoryRetentionDelay' => 30])->toArray();
        $this->assertSame(30, $data['attributeHistoryRetentionDelay']);
        $this->assertSame(30, self::getEntityManager()->find(Workspace::class, $workspace->getId())->getAttributeHistoryRetentionDelay());

        $this->api('PATCH', '/workspaces/'.$workspace->getId(), self::USER, ['attributeHistoryRetentionDelay' => 4000]);
        $this->assertResponseStatusCodeSame(422);
        $this->api('PATCH', '/workspaces/'.$workspace->getId(), self::USER, ['attributeHistoryRetentionDelay' => -1]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testDisablingTheHistoryDeletesTheVersions(): void
    {
        $workspace = $this->createScene();
        $workspace = self::getEntityManager()->find(Workspace::class, $workspace->getId());
        $workspace->setOwnerId(self::USER);
        self::getEntityManager()->flush();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Second']]);
        $this->assertCount(2, $this->findVersions($asset));

        $data = $this->api('PATCH', '/workspaces/'.$workspace->getId(), self::USER, ['attributeHistoryEnabled' => false])->toArray();
        $this->assertFalse($data['attributeHistoryEnabled']);

        $this->assertSame([], $this->findVersions($asset));
        $asset = $this->api('GET', '/assets/'.$asset->getId())->toArray();
        $this->assertTrue($asset['capabilities']['editAttributes']);
        $this->assertFalse($asset['capabilities']['attributeHistory']);

        $data = $this->api('PATCH', '/workspaces/'.$workspace->getId(), self::USER, ['attributeHistoryEnabled' => true])->toArray();
        $this->assertTrue($data['attributeHistoryEnabled']);
    }

    public function testTheCommandAppliesTheRetentionDelay(): void
    {
        $workspace = $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Second']]);
        [$old, $recent] = $this->findVersions($asset);
        $this->setCreatedAt($old, new \DateTimeImmutable('-40 days'));
        $this->setCreatedAt($recent, new \DateTimeImmutable('-20 days'));

        $this->assertSame(0, $this->runPurge(), 'No retention: nothing is deleted');
        $this->assertCount(2, $this->findVersions($asset));

        $em = self::getEntityManager();
        $em->find(Workspace::class, $workspace->getId())->setAttributeHistoryRetentionDelay(30);
        $em->flush();
        $this->assertSame(1, $this->runPurge());
        $this->assertSame([$recent->getId()], array_map(static fn (AttributeVersion $v): string => $v->getId(), $this->findVersions($asset)));
    }

    public function testTheCommandDeletesTheVersionsOfADisabledHistory(): void
    {
        $workspace = $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);
        $this->assertCount(1, $this->findVersions($asset));

        // Disabled without the asynchronous deletion
        $em = self::getEntityManager();
        $em->find(Workspace::class, $workspace->getId())->setAttributeHistoryEnabled(false);
        $em->flush();

        $this->assertSame(1, $this->runPurge());
        $this->assertSame([], $this->findVersions($asset));
    }

    private function setCreatedAt(AttributeVersion $version, \DateTimeImmutable $date): void
    {
        self::getEntityManager()->getConnection()->executeStatement(
            'UPDATE attribute_version SET created_at = :date WHERE id = :id',
            ['date' => $date->format('Y-m-d H:i:s'), 'id' => $version->getId()],
        );
    }

    private function runPurge(): int
    {
        self::getEntityManager()->clear();
        $tester = new CommandTester(self::getService(PurgeAttributeVersionsCommand::class));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        preg_match('/(\d+) attribute versions deleted\.\s*$/', $tester->getDisplay(), $matches);

        return (int) ($matches[1] ?? -1);
    }
}
