<?php

declare(strict_types=1);

namespace App\Tests\Functional\Attribute;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Model\AuditLogActionEnum;
use App\Service\Asset\Attribute\AssetNameFiller;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use App\Tests\Functional\AuditLog\AuditLogTestTrait;

/**
 * The suggestions (values waiting for a review) are not values of the asset until an editor of
 * its attributes accepts them.
 */
final class AttributeSuggestionReviewTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;
    use AuditLogTestTrait;

    private const string VENDOR = 'ai.describer';

    private AttributeDefinition $title;
    private AttributeDefinition $keywords;

    /**
     * USER owns a public asset of a workspace where OTHER is a member: OTHER reads it but cannot
     * edit its attributes.
     */
    private function setUpScene(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $this->addUserOnWorkspace(self::USER, $workspace->getId());
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());

        $this->title = $this->createAttributeDefinition(['name' => 'Title', 'slug' => 'title']);
        $this->keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'slug' => 'keywords', 'multiple' => true]);
    }

    /**
     * @param array<array{0: AttributeDefinition, 1: string, 2?: int}> $values definition, value, status
     */
    private function createSceneAsset(array $values): Asset
    {
        return $this->createAsset([
            'ownerId' => self::USER,
            'public' => true,
            'attributes' => array_map(static fn (array $v): array => [
                'definition' => $v[0],
                'value' => $v[1],
                'status' => $v[2] ?? Attribute::STATUS_VALID,
                'originVendor' => Attribute::STATUS_VALID === ($v[2] ?? Attribute::STATUS_VALID) ? null : self::VENDOR,
            ], $values),
        ]);
    }

    public function testASuggestionIsNotAValueOfTheAsset(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sky', Attribute::STATUS_DECLINED],
        ]);

        $response = $this->api('GET', '/assets/'.$asset->getId(), self::USER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(['Sunset'], array_column($response->toArray()['attributes'], 'value'));

        $this->assertSame(['Sunset'], $this->listValues($asset, self::USER));
        $this->assertSame(['Sunrise'], $this->listValues($asset, self::USER, 'review_pending'));
        $this->assertSame(['sky'], $this->listValues($asset, self::USER, 'declined'));

        // A reader of the asset does not see the suggestions
        $this->assertSame(['Sunset'], $this->listValues($asset, self::OTHER));
        $this->api('GET', '/attributes', self::OTHER, options: ['query' => ['assetId' => $asset->getId(), 'status' => 'review_pending']]);
        $this->assertResponseStatusCodeSame(403);
        $this->api('GET', '/attributes/'.$this->findSuggestion($asset, 'Sunrise')->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testASuggestionDoesNotPreventTheFillingFromTheName(): void
    {
        $this->setUpScene();
        $em = self::getEntityManager();
        $caption = $this->createAttributeDefinition(['name' => 'Caption', 'slug' => 'caption', 'no_flush' => true]);
        $caption->setFillFromName(true);
        $em->flush();
        $asset = $this->createSceneAsset([[$caption, 'Sunrise', Attribute::STATUS_REVIEW_PENDING]]);
        $asset = $em->find(Asset::class, $asset->getId());
        // The definitions filled from the name are cached per request
        self::getService(TemporaryCacheFactory::class)->reset();
        self::getService(AssetNameFiller::class)->fillName($asset, 'photo.jpg');
        $em->flush();

        $this->assertSame(['photo.jpg'], $this->getValues($asset, $caption, Attribute::STATUS_VALID));
        $this->assertSame(['Sunrise'], $this->getValues($asset, $caption, Attribute::STATUS_REVIEW_PENDING));
    }

    public function testAHumanValueLeavesTheSuggestionUntouched(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sky', Attribute::STATUS_REVIEW_PENDING],
        ]);

        $this->api('POST', '/assets/'.$asset->getId().'/attributes', self::USER, [
            'actions' => [
                ['action' => 'set', 'definitionId' => $this->title->getId(), 'value' => 'Dusk', 'origin' => 'human'],
                ['action' => 'set', 'definitionId' => $this->keywords->getId(), 'value' => ['sea'], 'origin' => 'human'],
            ],
        ]);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['Dusk'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
        $this->assertSame(['Sunrise'], $this->getValues($asset, $this->title, Attribute::STATUS_REVIEW_PENDING));
        $this->assertSame(['sea'], $this->getValues($asset, $this->keywords, Attribute::STATUS_VALID));
        $this->assertSame(['sky'], $this->getValues($asset, $this->keywords, Attribute::STATUS_REVIEW_PENDING));

        // A new value next to the suggestion of a single-valued attribute is no duplicate
        $this->api('DELETE', '/attributes/'.$this->findValue($asset, $this->title)->getId(), self::USER);
        $this->assertResponseIsSuccessful();
        $this->api('POST', '/attributes', self::USER, [
            'asset' => '/assets/'.$asset->getId(),
            'definitionId' => $this->title->getId(),
            'value' => 'Night',
            'origin' => 'human',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(['Night'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
    }

    public function testWritingASuggestionIsNoChangeOfTheAsset(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([[$this->title, 'Sunset']]);
        $this->purgeLogs();

        $this->api('POST', '/assets/'.$asset->getId().'/attributes', self::USER, [
            'actions' => [
                ['action' => 'set', 'definitionId' => $this->title->getId(), 'value' => 'Sunrise', 'origin' => 'machine', 'status' => 'review_pending'],
                ['action' => 'add', 'definitionId' => $this->keywords->getId(), 'value' => 'sky', 'origin' => 'machine', 'status' => 'review_pending'],
            ],
        ]);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['Sunset'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
        $this->assertSame(['Sunrise'], $this->getValues($asset, $this->title, Attribute::STATUS_REVIEW_PENDING));
        $this->assertSame(['sky'], $this->getValues($asset, $this->keywords, Attribute::STATUS_REVIEW_PENDING));
        $this->assertSame([], $this->findLogs(AuditLogActionEnum::AssetAttributeChanged, $asset->getId()));
    }

    public function testAcceptingASingleValuedSuggestionReplacesTheValue(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
        ]);
        $this->purgeLogs();
        $suggestion = $this->findSuggestion($asset, 'Sunrise');

        $response = $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::USER, ['decision' => 'accept']);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('valid', $response->toArray()['status']);

        $this->assertSame(['Sunrise'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
        $this->assertSame([], $this->getValues($asset, $this->title, Attribute::STATUS_REVIEW_PENDING));
        $accepted = self::getEntityManager()->find(Attribute::class, $suggestion->getId());
        $this->assertSame(Attribute::ORIGIN_MACHINE, $accepted->getOrigin());
        $this->assertSame(self::VENDOR, $accepted->getOriginVendor());
        $this->assertSame(KeycloakClientTestMock::USER_UID, $accepted->getOriginUserId(), 'The value is validated by the user accepting it');
        $this->assertTrue($accepted->isValidated());

        $log = $this->findLog(AuditLogActionEnum::AttributeSuggestionAccepted, $asset->getId());
        $entry = $log->getData()['suggestions'][0];
        $this->assertSame(['Title', 'Sunrise', ['Sunset'], self::VENDOR], [$entry['definitionName'], $entry['value'], $entry['replaced'], $entry['originVendor']]);
        $this->assertSame([], $this->findLogs(AuditLogActionEnum::AssetAttributeChanged, $asset->getId()));

        // Only a suggestion waiting for a review is reviewed
        $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::USER, ['decision' => 'decline']);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAcceptingAMultiValuedSuggestionAddsTheValue(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->keywords, 'sky'],
            [$this->keywords, 'sea', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sky', Attribute::STATUS_REVIEW_PENDING],
        ]);

        foreach (['sea', 'sky'] as $value) {
            $this->api('POST', '/attributes/'.$this->findSuggestion($asset, $value)->getId().'/review', self::USER, ['decision' => 'accept']);
            $this->assertResponseStatusCodeSame(200);
        }

        $values = $this->getValues($asset, $this->keywords, Attribute::STATUS_VALID);
        sort($values);
        $this->assertSame(['sea', 'sky'], $values, 'The suggestion of a value the asset has is dropped');
        $this->assertSame([], $this->getValues($asset, $this->keywords, Attribute::STATUS_REVIEW_PENDING));
    }

    public function testAcceptingASuggestionBeyondTheMaximumIsRefused(): void
    {
        $this->setUpScene();
        $this->keywords->setMinEntries(2);
        $this->keywords->setMaxEntries(2);
        $em = self::getEntityManager();
        $em->persist($this->keywords);
        $em->flush();
        $asset = $this->createSceneAsset([
            [$this->keywords, 'sky'],
            [$this->keywords, 'sea', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sun', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sky', Attribute::STATUS_REVIEW_PENDING],
        ]);

        // Every suggestion at once would make 3 values
        $response = $this->api('POST', '/attributes/review', self::USER, ['decision' => 'accept', 'assetId' => $asset->getId()]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" accepts 2 values at most', $response->toArray(false)['detail']);
        $this->assertSame(['sky'], $this->getValues($asset, $this->keywords, Attribute::STATUS_VALID));
        $this->assertCount(3, $this->getValues($asset, $this->keywords, Attribute::STATUS_REVIEW_PENDING));

        // One by one up to the maximum, the minimum being reached on the way; a value the asset has adds nothing
        foreach (['sky', 'sea'] as $value) {
            $this->api('POST', '/attributes/'.$this->findSuggestion($asset, $value)->getId().'/review', self::USER, ['decision' => 'accept']);
            $this->assertResponseStatusCodeSame(200);
        }

        $this->api('POST', '/attributes/'.$this->findSuggestion($asset, 'sun')->getId().'/review', self::USER, ['decision' => 'accept']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertEqualsCanonicalizing(['sky', 'sea'], $this->getValues($asset, $this->keywords, Attribute::STATUS_VALID));

        // Declining is always possible
        $this->api('POST', '/attributes/'.$this->findSuggestion($asset, 'sun')->getId().'/review', self::USER, ['decision' => 'decline']);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testDecliningKeepsTheSuggestionAside(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
        ]);
        $this->purgeLogs();

        $response = $this->api('POST', '/attributes/'.$this->findSuggestion($asset, 'Sunrise')->getId().'/review', self::USER, ['decision' => 'decline']);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('declined', $response->toArray()['status']);

        $this->assertSame(['Sunset'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
        $this->assertSame(['Sunrise'], $this->getValues($asset, $this->title, Attribute::STATUS_DECLINED));
        $this->assertSame('Sunrise', $this->findLog(AuditLogActionEnum::AttributeSuggestionDeclined, $asset->getId())->getData()['suggestions'][0]['value']);
    }

    public function testReviewingRequiresTheRightToEditTheAttributes(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
        ]);
        $suggestion = $this->findSuggestion($asset, 'Sunrise');

        $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::OTHER, ['decision' => 'accept']);
        $this->assertResponseStatusCodeSame(403);
        $this->api('POST', '/attributes/review', self::OTHER, ['decision' => 'accept', 'assetId' => $asset->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->api('POST', '/attributes/review', self::OTHER, ['decision' => 'accept', 'ids' => [$suggestion->getId()]]);
        $this->assertResponseStatusCodeSame(403);

        $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::USER, ['decision' => 'maybe']);
        $this->assertResponseStatusCodeSame(422);
        $this->api('POST', '/attributes/'.$this->findValue($asset, $this->title)->getId().'/review', self::USER, ['decision' => 'accept']);
        $this->assertResponseStatusCodeSame(400);

        $this->assertSame(['Sunset'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
    }

    public function testEverySuggestionOfAnAssetIsReviewedAtOnce(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sea', Attribute::STATUS_REVIEW_PENDING],
            [$this->keywords, 'sun', Attribute::STATUS_REVIEW_PENDING],
        ]);
        $other = $this->createSceneAsset([[$this->keywords, 'moon', Attribute::STATUS_REVIEW_PENDING]]);
        $this->purgeLogs();

        $this->api('POST', '/attributes/review', self::USER, [
            'decision' => 'decline',
            'assetId' => $asset->getId(),
            'ids' => [$this->findSuggestion($asset, 'sun')->getId()],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['sun'], $this->getValues($asset, $this->keywords, Attribute::STATUS_DECLINED));

        $this->api('POST', '/attributes/review', self::USER, ['decision' => 'accept', 'assetId' => $asset->getId()]);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['Sunrise'], $this->getValues($asset, $this->title, Attribute::STATUS_VALID));
        $this->assertSame(['sea'], $this->getValues($asset, $this->keywords, Attribute::STATUS_VALID));
        $this->assertSame(['sun'], $this->getValues($asset, $this->keywords, Attribute::STATUS_DECLINED));
        $this->assertSame(['moon'], $this->getValues($other, $this->keywords, Attribute::STATUS_REVIEW_PENDING), 'The suggestions of another asset are left');
        $this->assertSame(KeycloakClientTestMock::USER_UID, $this->findValue($asset, $this->title)->getOriginUserId());
        $this->assertSame(KeycloakClientTestMock::USER_UID, $this->findValue($asset, $this->keywords)->getOriginUserId());
        $this->assertNull($this->findSuggestion($other, 'moon')->getOriginUserId());
        $declined = self::getEntityManager()->getRepository(Attribute::class)->findOneBy(['asset' => $asset->getId(), 'value' => 'sun']);
        $this->assertNull($declined->getOriginUserId(), 'A declined suggestion is validated by nobody');
        $this->assertCount(2, $this->findLog(AuditLogActionEnum::AttributeSuggestionAccepted, $asset->getId())->getData()['suggestions']);

        // The suggestion of another asset is not reached through this one
        $this->api('POST', '/attributes/review', self::USER, [
            'decision' => 'accept',
            'assetId' => $asset->getId(),
            'ids' => [$this->findSuggestion($other, 'moon')->getId()],
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->api('POST', '/attributes/review', self::USER, ['decision' => 'accept']);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testASuggestionAcceptedByAnOAuthClientIsNotValidated(): void
    {
        $this->setUpScene();
        $asset = $this->createSceneAsset([
            [$this->title, 'Sunset'],
            [$this->title, 'Sunrise', Attribute::STATUS_REVIEW_PENDING],
        ]);
        $suggestion = $this->findSuggestion($asset, 'Sunrise');

        self::createClient()->request('POST', '/attributes/'.$suggestion->getId().'/review', [
            'headers' => ['Authorization' => 'Bearer '.KeycloakClientTestMock::getClientCredentialJwt('asset:edit')],
            'json' => ['decision' => 'accept'],
        ]);
        $this->assertResponseStatusCodeSame(200);

        $accepted = $this->findValue($asset, $this->title);
        $this->assertSame('Sunrise', $accepted->getValue());
        $this->assertNull($accepted->getOriginUserId());
        $this->assertFalse($accepted->isValidated());
    }

    /**
     * @return string[]
     */
    private function listValues(Asset $asset, string $userId, ?string $status = null): array
    {
        $query = ['assetId' => $asset->getId()];
        if (null !== $status) {
            $query['status'] = $status;
        }
        $response = $this->api('GET', '/attributes', $userId, options: ['query' => $query]);
        $this->assertResponseStatusCodeSame(200);

        return array_map(static fn (array $a): string => (string) $a['value'], $response->toArray()['member']);
    }

    /**
     * @return string[]
     */
    private function getValues(Asset $asset, AttributeDefinition $definition, int $status): array
    {
        $em = self::getEntityManager();
        $em->clear();

        return array_map(static fn (Attribute $attribute): string => (string) $attribute->getValue(), $em->getRepository(Attribute::class)->findBy([
            'asset' => $asset->getId(),
            'definition' => $definition->getId(),
            'status' => $status,
        ]));
    }

    private function findSuggestion(Asset $asset, string $value): Attribute
    {
        return self::getEntityManager()->getRepository(Attribute::class)->findOneBy([
            'asset' => $asset->getId(),
            'value' => $value,
            'status' => Attribute::STATUS_REVIEW_PENDING,
        ]);
    }

    private function findValue(Asset $asset, AttributeDefinition $definition): Attribute
    {
        return self::getEntityManager()->getRepository(Attribute::class)->findOneBy([
            'asset' => $asset->getId(),
            'definition' => $definition->getId(),
            'status' => Attribute::STATUS_VALID,
        ]);
    }
}
