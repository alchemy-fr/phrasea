<?php

declare(strict_types=1);

namespace App\Tests\Functional\AttributeVersion;

use App\Attribute\Version\AttributeTextPatcher;
use App\Attribute\Version\AttributeVersionRecorder;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeVersion;
use App\Model\AuditActorTypeEnum;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * The recording of the attribute versions: through the UnitOfWork and through the batch updates.
 */
final class AttributeVersionRecordTest extends AbstractDataboxTestCase
{
    use AttributeVersionTestTrait;

    public function testAChangeThroughTheUnitOfWorkIsVersioned(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset([
            'attributes' => [['definition' => $title, 'value' => 'Old title', 'originVendor' => 'aws']],
        ]);
        $this->purgeVersions();

        $em = self::getEntityManager();
        $this->findAttribute($asset, $title)->setValue('New title');
        $em->flush();

        $versions = $this->findVersions($asset);
        $this->assertCount(1, $versions);
        $version = $versions[0];
        $this->assertSame($title->getId(), $version->getDefinition()->getId());
        $this->assertSame($asset->getWorkspaceId(), $version->getWorkspaceId());
        $this->assertNull($version->getLocale());
        $this->assertSame(['New title'], $version->getAdded());
        $this->assertCount(1, $version->getRemoved());
        $this->assertSame('Old title', $version->getRemoved()[0]['value']);
        $this->assertSame('aws', $version->getRemoved()[0]['originVendor']);
        $this->assertSame(Attribute::ORIGIN_MACHINE, $version->getRemoved()[0]['origin']);
        $this->assertArrayNotHasKey('id', $version->getRemoved()[0]);
        $this->assertNull($version->getPatch());
    }

    public function testABatchIsVersionedPerAttributeWithItsOperationId(): void
    {
        $workspace = $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $a1 = $this->createUserAsset(['attributes' => [
            ['definition' => $title, 'value' => 'One'],
            ['definition' => $keywords, 'value' => 'sea'],
        ]]);
        $a2 = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'Two']]]);
        $this->purgeVersions();

        $this->batchOnAssets($workspace, [$a1, $a2], [
            ['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Same title'],
            ['action' => 'add', 'definitionId' => $keywords->getId(), 'value' => 'wave'],
        ]);

        $versions = [...$this->findVersions($a1), ...$this->findVersions($a2)];
        $this->assertCount(4, $versions);
        $operationIds = array_unique(array_map(static fn (AttributeVersion $v): ?string => $v->getOperationId(), $versions));
        $this->assertCount(1, $operationIds);
        $this->assertNotNull($operationIds[0]);
        foreach ($versions as $version) {
            $this->assertSame(AuditActorTypeEnum::User, $version->getActorType());
            $this->assertSame(self::USER, $version->getUserId());
        }

        $keywordVersions = $this->findVersions($a1, $keywords);
        $this->assertSame([], $keywordVersions[0]->getRemoved());
        $this->assertSame(['wave'], $keywordVersions[0]->getAdded());
        $this->assertSame(['wave'], $this->findVersions($a2, $keywords)[0]->getAdded());
    }

    public function testTheInitialFillingIsNotVersioned(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset([
            'attributes' => [['definition' => $title, 'value' => 'From the file', 'origin' => Attribute::ORIGIN_INITIAL]],
        ]);
        $fallback = $this->createUserAsset([
            'attributes' => [['definition' => $title, 'value' => 'Fallback', 'origin' => Attribute::ORIGIN_FALLBACK_PERSISTED]],
        ]);
        $machine = $this->createUserAsset([
            'attributes' => [['definition' => $title, 'value' => 'From a model', 'origin' => Attribute::ORIGIN_MACHINE]],
        ]);

        $this->assertSame([], $this->findVersions($asset));
        $this->assertSame([], $this->findVersions($fallback));
        $this->assertCount(1, $this->findVersions($machine));

        // Once filled, a change of the initial value is versioned
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Changed']]);
        $versions = $this->findVersions($asset);
        $this->assertCount(1, $versions);
        $this->assertSame(Attribute::ORIGIN_INITIAL, $versions[0]->getRemoved()[0]['origin']);
    }

    public function testMetadataChangesAndSuggestionsAreNotVersioned(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset([
            'attributes' => [['definition' => $title, 'value' => 'A title']],
        ]);
        $this->purgeVersions();

        $em = self::getEntityManager();
        $attribute = $this->findAttribute($asset, $title);
        $attribute->setConfidence(0.5);
        $attribute->setOriginVendor('another');
        $attribute->setPosition(3);
        $em->flush();

        $suggestion = new Attribute();
        $suggestion->setAsset($em->find(Asset::class, $asset->getId()));
        $suggestion->setDefinition($title);
        $suggestion->setValue('A suggestion');
        $suggestion->setOrigin(Attribute::ORIGIN_MACHINE);
        $suggestion->setStatus(Attribute::STATUS_REVIEW_PENDING);
        $em->persist($suggestion);
        $em->flush();

        $this->assertSame([], $this->findVersions($asset));
    }

    public function testAnAcceptedSuggestionIsVersioned(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset([
            'attributes' => [
                ['definition' => $title, 'value' => 'Current'],
                ['definition' => $title, 'value' => 'Suggested', 'status' => Attribute::STATUS_REVIEW_PENDING],
            ],
        ]);
        $this->purgeVersions();

        $suggestion = $this->findAttribute($asset, $title, 'Suggested');
        $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::USER, ['decision' => 'accept']);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['Suggested'], $this->getValues($asset, $title));
        $versions = $this->findVersions($asset);
        $this->assertCount(1, $versions);
        $this->assertSame('Current', $versions[0]->getRemoved()[0]['value']);
        $this->assertSame(['Suggested'], $versions[0]->getAdded());
    }

    public function testALongTextIsStoredAsAPatch(): void
    {
        $this->createScene();
        $description = $this->createAttributeDefinition(['name' => 'Description', 'type' => 'textarea']);
        // The values are stored trimmed
        $old = trim(str_repeat('A long description of the asset, with many words. ', 40));
        $new = substr_replace($old, 'some', 1000, 4);
        $asset = $this->createUserAsset([
            'attributes' => [['definition' => $description, 'value' => $old, 'originVendor' => 'ocr']],
        ]);
        $this->purgeVersions();

        $this->batch($asset, [['action' => 'set', 'definitionId' => $description->getId(), 'value' => $new]]);

        $versions = $this->findVersions($asset);
        $this->assertCount(1, $versions);
        $version = $versions[0];
        $this->assertNotNull($version->getPatch());
        $this->assertLessThan(strlen($old), strlen($version->getPatch()));
        $this->assertSame([], $version->getAdded());
        $this->assertNull($version->getRemoved()[0]['value']);
        $this->assertSame('ocr', $version->getRemoved()[0]['originVendor']);
        $this->assertSame(AttributeTextPatcher::hash($new), $version->getBaseHash());
        $this->assertSame(AttributeTextPatcher::hash($old), $version->getResultHash());
        $this->assertSame($old, (new AttributeTextPatcher())->apply($version->getPatch(), $new));
    }

    public function testAShortTextIsStoredInFull(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $old = str_repeat('a', AttributeVersionRecorder::TEXT_DIFF_MIN_LENGTH - 1);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => $old]]]);
        $this->purgeVersions();

        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => $old.'b']]);

        $version = $this->findVersions($asset)[0];
        $this->assertNull($version->getPatch());
        $this->assertSame($old, $version->getRemoved()[0]['value']);
        $this->assertSame([$old.'b'], $version->getAdded());
    }

    public function testATranslatedValueIsVersionedPerLocale(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title', 'translatable' => true]);
        $asset = $this->createUserAsset(['attributes' => [
            ['definition' => $title, 'value' => 'Hello', 'locale' => 'en'],
            ['definition' => $title, 'value' => 'Bonjour', 'locale' => 'fr'],
        ]]);
        $this->purgeVersions();

        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'locale' => 'fr', 'value' => 'Salut']]);

        $versions = $this->findVersions($asset);
        $this->assertCount(1, $versions);
        $this->assertSame('fr', $versions[0]->getLocale());
        $this->assertSame('Bonjour', $versions[0]->getRemoved()[0]['value']);
    }

    public function testNothingIsRecordedWhenTheHistoryIsDisabled(): void
    {
        $workspace = $this->createScene();
        $workspace->setAttributeHistoryEnabled(false);
        self::getEntityManager()->flush();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'One']]]);

        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Two']]);
        $em = self::getEntityManager();
        $this->findAttribute($asset, $title)->setValue('Three');
        $em->flush();

        $this->assertSame([], $this->findVersions($asset));
    }

    public function testTheVersionsAreDeletedWithTheAsset(): void
    {
        $this->createScene();
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createUserAsset(['attributes' => [['definition' => $title, 'value' => 'One']]]);
        $this->batch($asset, [['action' => 'set', 'definitionId' => $title->getId(), 'value' => 'Two']]);
        $this->assertNotEmpty($this->findVersions($asset));

        $em = self::getEntityManager();
        $em->remove($em->find(Asset::class, $asset->getId()));
        $em->flush();

        $this->assertSame(0, (int) $em->createQueryBuilder()
            ->select('COUNT(v.id)')
            ->from(AttributeVersion::class, 'v')
            ->getQuery()
            ->getSingleScalarResult());
    }
}
