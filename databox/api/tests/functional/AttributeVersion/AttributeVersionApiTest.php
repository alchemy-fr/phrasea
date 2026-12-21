<?php

declare(strict_types=1);

namespace App\Tests\Functional\AttributeVersion;

use App\Attribute\Version\AttributeTextPatcher;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * GET /attribute-versions?assetId=…: the history of the attributes of an asset.
 */
final class AttributeVersionApiTest extends AbstractDataboxTestCase
{
    use AttributeVersionTestTrait;

    public function testListTheVersionsOfAnAsset(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);
        $other = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'Other']]]);
        $this->purgeVersions();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Second']]);
        $this->batch($asset, [['action' => 'add', 'definitionId' => $keywords->getId(), 'value' => 'sea']]);
        $this->batch($other, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Changed']]);

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();

        $this->assertCount(2, $data);
        [$last, $first] = $data;
        $this->assertSame('Keywords', $last['definitionName']);
        $this->assertTrue($last['multiple']);
        $this->assertSame([], $last['removed']);
        $this->assertSame(['sea'], $last['added']);
        $this->assertSame('Title', $first['definitionName']);
        $this->assertSame($asset->getId(), $first['assetId']);
        $this->assertSame('First', $first['removed'][0]['value']);
        $this->assertSame('machine', $first['removed'][0]['origin']);
        $this->assertSame(['Second'], $first['added']);
        $this->assertSame(self::USER, $first['userId']);
        $this->assertTrue($first['restorable']);
        $this->assertNotEmpty($first['operationId']);
        $this->assertNotEmpty($first['createdAt']);

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId().'&definitionId='.$title->getId(), self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();
        $this->assertCount(1, $data);

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId().'&limit=1&page=2', self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();
        $this->assertSame([$first['id']], array_column($data, 'id'));
    }

    public function testATextPatchIsListedAsADiff(): void
    {
        $this->createScene();
        $description = $this->createAttributeDefinition(['name' => 'Description', 'type' => 'textarea']);
        $old = trim(str_repeat('An old long text, with many words. ', 30));
        $asset = $this->createUserAsset(['attributes' => [['definition' => $description, 'value' => $old]]]);
        $this->purgeVersions();
        $this->batch($asset, [['action' => 'set', 'definitionId' => $description->getId(), 'value' => substr_replace($old, 'new', 3, 3)]]);

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();

        $this->assertCount(1, $data);
        $this->assertNull($data[0]['removed'][0]['value'] ?? null);
        $hunks = $data[0]['textDiff'];
        $this->assertContains(['op' => AttributeTextPatcher::HUNK_REMOVED, 'text' => 'old'], $hunks);
        $this->assertContains(['op' => AttributeTextPatcher::HUNK_ADDED, 'text' => 'new'], $hunks);
    }

    public function testTheHistoryRequiresTheEditionOfTheAttributes(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);

        $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(403);
        // Anonymous users may read a public asset, not edit it
        $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), null);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testANonEditableDefinitionIsNotRestorable(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition([
            'name' => 'Rights',
            'policy' => $this->createAttributePolicy(['name' => 'Locked', 'editable' => false]),
        ]);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();

        $this->assertCount(1, $data);
        $this->assertFalse($data[0]['restorable']);
    }

    public function testAHiddenDefinitionIsNotListed(): void
    {
        $this->createScene();
        $secret = $this->createAttributeDefinition([
            'name' => 'Secret',
            'policy' => $this->createAttributePolicy(['name' => 'Private', 'public' => false]),
        ]);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $secret, 'value' => 'Hidden']]]);
        $this->assertCount(1, $this->findVersions($asset));

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();

        $this->assertSame([], $data);
    }

    public function testNothingIsListedWhenTheHistoryIsDisabled(): void
    {
        $workspace = $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'First']]]);
        $this->assertCount(1, $this->findVersions($asset));
        $em = self::getEntityManager();
        $em->find($workspace::class, $workspace->getId())->setAttributeHistoryEnabled(false);
        $em->flush();

        $data = $this->api('GET', '/attribute-versions?assetId='.$asset->getId(), self::USER, options: [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray();

        $this->assertSame([], $data);
    }
}
