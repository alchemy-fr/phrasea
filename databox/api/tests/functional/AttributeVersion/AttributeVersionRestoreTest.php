<?php

declare(strict_types=1);

namespace App\Tests\Functional\AttributeVersion;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeVersion;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * POST /attribute-versions/restore.
 */
final class AttributeVersionRestoreTest extends AbstractDataboxTestCase
{
    use AttributeVersionTestTrait;

    public function testUndoAVersion(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset([
            'attributes' => [['definition' => $title, 'value' => 'Old title', 'originVendor' => 'aws']],
        ]);
        $this->purgeVersions();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'New title']]);
        $versionId = $this->findVersions($asset)[0]->getId();

        $preview = $this->restore(['versionIds' => [$versionId], 'dryRun' => true]);
        $this->assertSame([
            'assets' => 1,
            'changes' => 1,
            'conflicts' => 0,
            'notEditable' => 0,
            'unchanged' => 0,
            'unavailable' => 0,
            'next' => null,
            'truncated' => false,
        ], $preview);
        $this->assertSame(['New title'], $this->getValues($asset, $title));

        $result = $this->restore(['versionIds' => [$versionId]]);
        $this->assertSame(1, $result['changes']);
        $this->assertSame(['Old title'], $this->getValues($asset, $title));
        $restored = $this->findAttribute($asset, $title);
        $this->assertSame('aws', $restored->getOriginVendor());
        $this->assertSame(Attribute::ORIGIN_MACHINE, $restored->getOrigin());

        // The restoration is a version too, and can be undone
        $versions = $this->findVersions($asset);
        $this->assertCount(2, $versions);
        $this->restore(['versionIds' => [$versions[1]->getId()]]);
        $this->assertSame(['New title'], $this->getValues($asset, $title));

        // Nothing left to change
        $result = $this->restore(['versionIds' => [$versions[1]->getId()], 'dryRun' => true]);
        $this->assertSame([0, 1], [$result['changes'], $result['unchanged']]);
    }

    public function testUndoAnOperationOnSeveralAssets(): void
    {
        $workspace = $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $assets = [];
        foreach (['One', 'Two', 'Three'] as $name) {
            $assets[] = $this->createUserAsset(['attributes' => [
                ['definition' => $title, 'value' => $name],
                ['definition' => $keywords, 'value' => 'sea'],
                ['definition' => $keywords, 'value' => 'sky'],
            ]]);
        }
        $this->purgeVersions();

        $this->batchOnAssets($workspace, $assets, [
            ['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Same'],
            ['action' => 'delete', 'definitionId' => $keywords->getId(), 'value' => 'sky'],
            ['action' => 'add', 'definitionId' => $keywords->getId(), 'value' => 'wave'],
        ]);
        $operationId = $this->findVersions($assets[0])[0]->getOperationId();
        $this->assertNotNull($operationId);
        $this->assertSame(['Same'], $this->getValues($assets[2], $title));
        $this->assertSame(['sea', 'wave'], $this->getValues($assets[2], $keywords));

        $result = $this->restore(['operationId' => $operationId]);
        $this->assertSame([3, 6, 0, null], [$result['assets'], $result['changes'], $result['conflicts'], $result['next']]);
        foreach (['One', 'Two', 'Three'] as $i => $name) {
            $this->assertSame([$name], $this->getValues($assets[$i], $title));
            $this->assertSame(['sea', 'sky'], $this->getValues($assets[$i], $keywords));
        }
    }

    public function testALaterChangeIsAConflict(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);
        $this->purgeVersions();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Second']]);
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Third']]);
        $first = $this->findVersions($asset)[0]->getId();

        $result = $this->restore(['versionIds' => [$first]]);
        $this->assertSame([0, 1, 0], [$result['assets'], $result['conflicts'], $result['changes']]);
        $this->assertSame(['Third'], $this->getValues($asset, $title));

        $result = $this->restore(['versionIds' => [$first], 'overwrite' => true]);
        $this->assertSame([1, 1], [$result['changes'], $result['conflicts']]);
        $this->assertSame(['First'], $this->getValues($asset, $title));
    }

    public function testRestoreToADate(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $untouched = $this->createAttributeDefinition(['name' => 'Untouched']);
        $asset = $this->createUserAsset(['attributes' => [
            ['definition' => $title, 'value' => 'Before'],
            ['definition' => $keywords, 'value' => 'sea'],
            ['definition' => $keywords, 'value' => 'sky'],
            ['definition' => $untouched, 'value' => 'Same'],
        ]]);
        $date = self::pause();

        $this->batch($asset, [
            ['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'After'],
            ['action' => 'delete', 'definitionId' => $keywords->getId(), 'value' => 'sky'],
            ['action' => 'add', 'definitionId' => $keywords->getId(), 'value' => 'wave'],
        ]);
        $this->batch($asset, [['action' => 'add', 'definitionId' => $keywords->getId(), 'value' => 'storm']]);
        $this->batch($asset, [['action' => 'delete', 'definitionId' => $title->getId()]]);

        $input = ['date' => self::formatDate($date), 'assets' => [$asset->getId()]];
        $preview = $this->restore([...$input, 'dryRun' => true]);
        $this->assertSame([1, 2, 0, 0], [$preview['assets'], $preview['changes'], $preview['conflicts'], $preview['unavailable']]);

        $this->restore($input);
        $this->assertSame(['Before'], $this->getValues($asset, $title));
        $this->assertSame(['sea', 'sky'], $this->getValues($asset, $keywords));
        $this->assertSame(['Same'], $this->getValues($asset, $untouched));
    }

    public function testRestoreSomeDefinitionsToADate(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $subject = $this->createAttributeDefinition(['name' => 'Subject']);
        $asset = $this->createUserAsset(['attributes' => [
            ['definition' => $title, 'value' => 'Title 1'],
            ['definition' => $subject, 'value' => 'Subject 1'],
        ]]);
        $date = self::pause();
        $this->batch($asset, [
            ['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Title 2'],
            ['action' => 'set', 'definitionId' => $subject->getId(), 'value' => 'Subject 2'],
        ]);

        $this->restore(['date' => self::formatDate($date), 'assets' => [$asset->getId()], 'definitionIds' => [$subject->getId()]]);

        $this->assertSame(['Title 2'], $this->getValues($asset, $title));
        $this->assertSame(['Subject 1'], $this->getValues($asset, $subject));
    }

    public function testALongTextIsRestoredExactly(): void
    {
        $this->createScene();
        $description = $this->createAttributeDefinition(['name' => 'Description', 'type' => 'textarea']);
        $v1 = "Première version : une longue description, été comme hiver.\n".trim(str_repeat('Lorem ipsum dolor sit amet. ', 60));
        $v2 = str_replace('Première', 'Deuxième', $v1)."\nUn ajout.";
        $v3 = preg_replace('/Lorem/', 'LOREM', $v2, 1);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $description, 'value' => $v1]]]);
        $date = self::pause();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $description->getId(), 'value' => $v2]]);
        $this->batch($asset, [['action' => 'set', 'definitionId' => $description->getId(), 'value' => $v3]]);
        foreach ($this->findVersions($asset) as $version) {
            if ($version->getSequence() > (int) $date->format('Uu')) {
                $this->assertNotNull($version->getPatch());
            }
        }

        $this->restore(['date' => self::formatDate($date), 'assets' => [$asset->getId()]]);

        $this->assertSame([$v1], $this->getValues($asset, $description));
    }

    public function testATextChangedOutsideOfTheHistoryIsUnavailable(): void
    {
        $this->createScene();
        $description = $this->createAttributeDefinition(['name' => 'Description', 'type' => 'textarea']);
        $old = trim(str_repeat('An old long text. ', 50));
        $asset = $this->createUserAsset(['attributes' => [['definition' => $description, 'value' => $old]]]);
        $date = self::pause();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $description->getId(), 'value' => substr_replace($old, 'new', 3, 3)]]);
        $versions = $this->findVersions($asset);
        $this->assertNotNull($versions[array_key_last($versions)]->getPatch());

        // A DQL write is not versioned
        self::getEntityManager()->createQueryBuilder()
            ->update(Attribute::class, 'a')
            ->set('a.value', ':value')
            ->andWhere('a.asset = :asset')
            ->setParameter('value', 'Rewritten elsewhere')
            ->setParameter('asset', $asset->getId())
            ->getQuery()
            ->execute();

        $result = $this->restore(['date' => self::formatDate($date), 'assets' => [$asset->getId()]]);

        $this->assertSame([0, 1], [$result['changes'], $result['unavailable']]);
        $this->assertSame(['Rewritten elsewhere'], $this->getValues($asset, $description));
    }

    public function testANonEditableDefinitionIsNotRestored(): void
    {
        $this->createScene();
        $rights = $this->createAttributeDefinition([
            'name' => 'Rights',
            'policy' => $this->createAttributePolicy(['name' => 'Locked', 'editable' => false]),
        ]);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $rights, 'value' => 'Before']]]);
        $date = self::pause();
        // The admin may edit any attribute
        $this->batch($asset, [['action' => 'set', 'definitionId' => $rights->getId(), 'value' => 'After']], KeycloakClientTestMock::ADMIN_UID);

        $result = $this->restore(['date' => self::formatDate($date), 'assets' => [$asset->getId()]]);

        $this->assertSame([0, 1], [$result['changes'], $result['notEditable']]);
        $this->assertSame(['After'], $this->getValues($asset, $rights));

        $result = $this->restore(['date' => self::formatDate($date), 'assets' => [$asset->getId()]], KeycloakClientTestMock::ADMIN_UID);
        $this->assertSame([1, 0], [$result['changes'], $result['notEditable']], json_encode($result));
        $this->assertSame(['Before'], $this->getValues($asset, $rights));
    }

    public function testRestoringRequiresTheEditionOfTheAttributes(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'Before']]]);
        $date = self::pause();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'After']]);
        $versions = $this->findVersions($asset);

        $this->restore(['date' => self::formatDate($date), 'assets' => [$asset->getId()]], self::OTHER, 403);
        $this->restore(['versionIds' => [$versions[array_key_last($versions)]->getId()]], self::OTHER, 404);
        $result = $this->restore(['operationId' => $versions[array_key_last($versions)]->getOperationId()], self::OTHER);
        $this->assertSame(0, $result['changes']);

        $this->api('POST', '/attribute-versions/restore', null, ['versionIds' => [$versions[0]->getId()]]);
        $this->assertResponseStatusCodeSame(401);

        $this->assertSame(['After'], $this->getValues($asset, $title));
    }

    public function testRestoringToADateRequiresTheHistory(): void
    {
        $workspace = $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'Before']]]);
        $workspace = self::getEntityManager()->find($workspace::class, $workspace->getId());
        $workspace->setAttributeHistoryEnabled(false);
        self::getEntityManager()->flush();

        $this->restore(['date' => self::formatDate(new \DateTimeImmutable()), 'assets' => [$asset->getId()]], self::USER, 400);
    }

    public function testAVersionOlderThanTheRetentionIsTruncated(): void
    {
        $workspace = $this->createScene();
        $workspace = self::getEntityManager()->find($workspace::class, $workspace->getId());
        $workspace->setAttributeHistoryRetentionDelay(10);
        self::getEntityManager()->flush();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'Before']]]);

        $result = $this->restore(['date' => self::formatDate(new \DateTimeImmutable('-11 days')), 'assets' => [$asset->getId()], 'dryRun' => true]);
        $this->assertTrue($result['truncated']);
        $result = $this->restore(['date' => self::formatDate(new \DateTimeImmutable('-9 days')), 'assets' => [$asset->getId()], 'dryRun' => true]);
        $this->assertFalse($result['truncated']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidInputProvider(): iterable
    {
        yield 'no mode' => [['dryRun' => true]];
        yield 'two modes' => [['versionIds' => ['018f2f6e-0000-7000-8000-000000000000'], 'operationId' => '018f2f6e-0000-7000-8000-000000000000']];
        yield 'a date without assets' => [['date' => '2026-01-01T00:00:00+00:00']];
        yield 'no version' => [['versionIds' => []]];
        yield 'not a UUID' => [['versionIds' => ['nope']]];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputProvider')]
    public function testAnInvalidInputIsRejected(array $input): void
    {
        $this->createScene();

        $this->restore($input, self::USER, 422);
    }

    public function testTheVersionsOfTheRestoredAttributesKeepTheirOrder(): void
    {
        $this->createScene();
        $keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $asset = $this->createUserAsset(['attributes' => [
            ['definition' => $keywords, 'value' => 'a', 'position' => 0],
            ['definition' => $keywords, 'value' => 'b', 'position' => 1],
        ]]);
        $this->purgeVersions();
        $this->batch($asset, [['action' => 'delete', 'definitionId' => $keywords->getId()]]);
        $this->assertSame([], $this->getValues($asset, $keywords));

        $this->restore(['versionIds' => array_map(static fn (AttributeVersion $v): string => $v->getId(), $this->findVersions($asset))]);

        $this->assertSame(['a', 'b'], $this->getValues($asset, $keywords));
        $this->assertSame(1, $this->findAttribute($asset, $keywords, 'b')->getPosition());
    }
}
