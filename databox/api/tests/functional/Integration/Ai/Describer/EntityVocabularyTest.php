<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Ai\Describer;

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
