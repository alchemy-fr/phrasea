<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Ai\Describer;

use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Integration\Ai\Describer\EntityVocabularyProvider;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;

class EntityVocabularyTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    public function testTheTermsAreMatchedOnTheirValueTranslationsAndSynonyms(): void
    {
        $list = $this->createEntityList(['name' => 'Colors']);
        $red = $this->createEntity($list, 'Red', ['translations' => ['fr' => 'Rouge'], 'synonyms' => ['en' => ['Crimson']]]);
        $green = $this->createEntity($list, 'Light green');
        $pending = $this->createEntity($list, 'Mauve', ['status' => AttributeEntity::STATUS_PENDING]);
        $this->createEntity($list, 'Black', ['status' => AttributeEntity::STATUS_REJECTED]);

        $vocabulary = $this->getProvider()->load($list, 'fr', false);

        $this->assertSame(['Light green', 'Rouge'], $vocabulary->getTerms(), 'Only the approved terms are offered');
        $this->assertSame($red->getId(), $vocabulary->match('red')?->getId());
        $this->assertSame($red->getId(), $vocabulary->match(' ROUGE ')?->getId());
        $this->assertSame($red->getId(), $vocabulary->match('crimson')?->getId());
        $this->assertSame($green->getId(), $vocabulary->match('light   GREEN')?->getId());
        $this->assertSame($pending->getId(), $vocabulary->match('mauve')?->getId());
        $this->assertNull($vocabulary->match('black'));
        $this->assertNull($vocabulary->match('Blue'));
    }

    public function testANewTermIsApprovedWhenTheListApprovesTheNewValues(): void
    {
        $list = $this->createEntityList(['name' => 'Subjects', 'allowNewValues' => true, 'approveNewValues' => true]);

        $entity = $this->getOrCreate($list, ' Mountain  lake ', true);

        $this->assertNotNull($entity);
        $this->assertSame('Mountain lake', $entity->getValue());
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $entity->getStatus());
        $this->assertNull($entity->getCreatorId());
        $this->assertSame($list->getId(), $entity->getList()->getId());
    }

    public function testANewTermIsPendingWhenTheListDoesNotApproveTheNewValues(): void
    {
        $list = $this->createEntityList(['name' => 'Subjects', 'allowNewValues' => true, 'approveNewValues' => false]);

        $entity = $this->getOrCreate($list, 'Mountain lake', true);

        $this->assertSame(AttributeEntity::STATUS_PENDING, $entity?->getStatus());
    }

    public function testNoTermIsCreatedWhenTheListOrTheIntegrationRefusesIt(): void
    {
        $closed = $this->createEntityList(['name' => 'Closed', 'allowNewValues' => false]);
        $open = $this->createEntityList(['name' => 'Open', 'allowNewValues' => true]);

        $this->assertNull($this->getOrCreate($closed, 'Mountain lake', true));
        $this->assertNull($this->getOrCreate($open, 'Mountain lake', false));
        $this->assertSame(0, $this->countEntities($closed));
        $this->assertSame(0, $this->countEntities($open));
    }

    public function testNoDuplicateIsCreated(): void
    {
        $list = $this->createEntityList(['name' => 'Subjects', 'allowNewValues' => true, 'approveNewValues' => false]);
        $pending = $this->createEntity($list, 'Lake', ['status' => AttributeEntity::STATUS_PENDING]);

        $provider = $this->getProvider();
        $vocabulary = $provider->load($list, 'en', true);

        $this->assertSame($pending->getId(), $provider->getOrCreate($vocabulary, 'lake')?->getId());
        $first = $provider->getOrCreate($vocabulary, 'Forest');
        $second = $provider->getOrCreate($vocabulary, 'FOREST');
        $this->assertNotNull($first);
        $this->assertSame($first->getId(), $second?->getId());

        // Added meanwhile, out of the loaded vocabulary
        $this->createEntity($list, 'River');
        $this->assertNotNull($river = $provider->getOrCreate($vocabulary, 'river'));
        $this->assertSame('River', $river->getValue());

        $this->assertSame(3, $this->countEntities($list));
    }

    public function testTheTermsOfAHierarchyHaveTheirPath(): void
    {
        $list = $this->createEntityList(['name' => 'Places', 'isHierarchy' => true]);
        $places = $this->createEntity($list, 'Places', ['translations' => ['fr' => 'Lieux']]);
        $provence = $this->createEntity($list, 'Provence', ['parent' => $places]);
        $brittany = $this->createEntity($list, 'Brittany', ['parent' => $places, 'translations' => ['fr' => 'Bretagne']]);
        $empty = $this->createEntity($list, '—', ['parent' => $brittany, 'placeholder' => true]);
        $southMill = $this->createEntity($list, 'Mill', ['parent' => $provence, 'translations' => ['fr' => 'Moulin']]);
        $westMill = $this->createEntity($list, 'Mill', ['parent' => $empty, 'translations' => ['fr' => 'Moulin']]);
        self::getEntityManager()->clear();
        $list = self::getEntityManager()->find(EntityList::class, $list->getId());

        $vocabulary = $this->getProvider()->load($list, 'fr', true);

        $this->assertEqualsCanonicalizing(
            ['Lieux', 'Lieux > Provence', 'Lieux > Bretagne', 'Lieux > Provence > Moulin', 'Lieux > Bretagne > Moulin'],
            $vocabulary->getTerms(),
            'The empty level is neither offered nor shown in the paths',
        );
        $this->assertSame($southMill->getId(), $vocabulary->match('Lieux > Provence > Moulin')?->getId());
        $this->assertSame($westMill->getId(), $vocabulary->match('lieux>bretagne >  MOULIN')?->getId());
        $this->assertSame('Moulin', $vocabulary->getLabel($vocabulary->match('Lieux > Bretagne > Moulin')));
        $this->assertSame($provence->getId(), $vocabulary->match('France > Provence')?->getId(), 'The last segment designates a single term');
        $this->assertNull($vocabulary->match('France > Moulin'), 'The last segment designates two terms');
        $this->assertSame($provence->getId(), $vocabulary->match('provence')?->getId(), 'A bare name designates a single term');
        $this->assertNull($vocabulary->match('Moulin'), 'A bare name designates two terms');
        $this->assertNull($vocabulary->match('—'));
    }

    public function testTheHomonymsOfAFlatListHaveTheirNote(): void
    {
        $list = $this->createEntityList(['name' => 'Cities']);
        $france = $this->createEntity($list, 'Paris');
        $texas = $this->createEntity($list, 'Paris', ['note' => 'Texas']);
        $lyon = $this->createEntity($list, 'Lyon', ['note' => 'Rhône']);

        $vocabulary = $this->getProvider()->load($list, 'en', false);

        $this->assertEqualsCanonicalizing(['Lyon', 'Paris', 'Paris (Texas)'], $vocabulary->getTerms());
        $this->assertSame($france->getId(), $vocabulary->match('paris')?->getId());
        $this->assertSame($texas->getId(), $vocabulary->match('Paris (Texas)')?->getId());
        $this->assertSame('Paris', $vocabulary->getLabel($texas));
        $this->assertSame($lyon->getId(), $vocabulary->match('Lyon')?->getId());
        $this->assertNull($vocabulary->match('France > Lyon'), 'A flat list has no path');
    }

    public function testTheTermsOutOfTheDepthsOfTheAttributeAreLeftOut(): void
    {
        $list = $this->createEntityList(['name' => 'Places', 'isHierarchy' => true, 'allowNewValues' => true]);
        $europe = $this->createEntity($list, 'Europe');
        $france = $this->createEntity($list, 'France', ['parent' => $europe]);
        $pending = $this->createEntity($list, 'Italy', ['parent' => $europe, 'status' => AttributeEntity::STATUS_PENDING]);
        $paris = $this->createEntity($list, 'Paris', ['parent' => $france]);
        $this->createEntity($list, 'Lyon', ['parent' => $france, 'status' => AttributeEntity::STATUS_PENDING]);
        $louvre = $this->createEntity($list, 'Louvre', ['parent' => $paris]);
        $provider = $this->getProvider();

        $countries = $provider->load($list, 'en', true, $this->createDefinition('country', $list, 1, 1));
        $this->assertSame(['Europe > France'], $countries->getTerms());
        $this->assertSame($pending->getId(), $countries->match('Italy')?->getId());
        $this->assertNull($countries->match('Lyon'), 'A pending term is bound to the depths too');
        $this->assertNull($countries->match('Europe'));
        $this->assertFalse($countries->isAllowNew(), 'A new term would be at the depth 0');
        $this->assertNull($provider->getOrCreate($countries, 'Spain'));

        $from = $provider->load($list, 'en', true, $this->createDefinition('from', $list, 2, null));
        $this->assertEqualsCanonicalizing(['Europe > France > Paris', 'Europe > France > Paris > Louvre'], $from->getTerms());
        $this->assertSame($louvre->getId(), $from->match('Louvre')?->getId());

        $upTo = $provider->load($list, 'en', true, $this->createDefinition('upto', $list, null, 1));
        $this->assertEqualsCanonicalizing(['Europe', 'Europe > France'], $upTo->getTerms());
        $this->assertTrue($upTo->isAllowNew());
        $this->assertNull($provider->getOrCreate($upTo, 'Paris'), 'An existing term out of the depths is neither used nor created again');
        $this->assertNull($provider->getOrCreate($upTo, 'Europe > Spain'), 'A path is not a new term');
        $this->assertSame(6, $this->countEntities($list));
        $this->assertSame('Spain', $provider->getOrCreate($upTo, 'Spain')?->getValue());
        $this->assertSame(7, $this->countEntities($list));
    }

    public function testATermAddedMeanwhileIsUsedWhenTheAttributeAcceptsIt(): void
    {
        $list = $this->createEntityList(['name' => 'Places', 'isHierarchy' => true, 'allowNewValues' => true]);
        $europe = $this->createEntity($list, 'Europe');
        $provider = $this->getProvider();
        $vocabulary = $provider->load($list, 'en', true, $this->createDefinition('place', $list, null, 1));

        $this->createEntity($list, '—', ['parent' => $europe, 'placeholder' => true]);
        $this->assertNull($provider->getOrCreate($vocabulary, '—'));

        $region = $this->createEntity($list, 'Region', ['parent' => $europe]);
        $this->createEntity($list, 'Georgia', ['parent' => $region]);
        $country = $this->createEntity($list, 'Georgia', ['parent' => $europe]);
        $this->assertSame($country->getId(), $provider->getOrCreate($vocabulary, 'georgia')?->getId());
    }

    public function testAnAmbiguousTermOfAHierarchyIsNeitherPickedNorCreated(): void
    {
        $list = $this->createEntityList(['name' => 'Places', 'isHierarchy' => true, 'allowNewValues' => true]);
        $france = $this->createEntity($list, 'France');
        $usa = $this->createEntity($list, 'USA');
        $provider = $this->getProvider();
        $vocabulary = $provider->load($list, 'en', true);

        // Added meanwhile, out of the loaded vocabulary
        $this->createEntity($list, 'Paris', ['parent' => $france]);
        $this->createEntity($list, 'Paris', ['parent' => $usa]);

        $this->assertNull($provider->getOrCreate($vocabulary, 'paris'));
        $this->assertSame(4, $this->countEntities($list));
    }

    private function createDefinition(string $slug, EntityList $list, ?int $minDepth, ?int $maxDepth): AttributeDefinition
    {
        $definition = $this->createAttributeDefinition([
            'name' => $slug,
            'slug' => $slug,
            'type' => EntityAttributeType::NAME,
            'list' => $list,
            'no_flush' => true,
        ]);
        $definition->setEntityHierarchyDepthMin($minDepth);
        $definition->setEntityHierarchyDepthMax($maxDepth);
        self::getEntityManager()->flush();

        return $definition;
    }

    private function getOrCreate(EntityList $list, string $term, bool $createEntities): ?AttributeEntity
    {
        $provider = $this->getProvider();

        return $provider->getOrCreate($provider->load($list, 'en', $createEntities), $term);
    }

    private function countEntities(EntityList $list): int
    {
        return self::getEntityManager()->getRepository(AttributeEntity::class)->count(['list' => $list->getId()]);
    }

    private function getProvider(): EntityVocabularyProvider
    {
        return self::getService(EntityVocabularyProvider::class);
    }
}
