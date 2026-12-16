<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use Alchemy\AclBundle\Entity\AccessControlEntry;
use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use App\Security\Acl\PreloadedPermissionRepository;
use App\Tests\Functional\AbstractDataboxTestCase;

class PreloadedPermissionRepositoryTest extends AbstractDataboxTestCase
{
    private const string USER = '10000000-0000-4000-8000-000000000001';
    private const string OTHER_USER = '10000000-0000-4000-8000-000000000002';
    private const string GROUP = '20000000-0000-4000-8000-000000000001';
    private const string OTHER_GROUP = '20000000-0000-4000-8000-000000000002';
    private const string OBJECT_A = '30000000-0000-4000-8000-00000000000a';
    private const string OBJECT_B = '30000000-0000-4000-8000-00000000000b';
    private const string OBJECT_C = '30000000-0000-4000-8000-00000000000c';
    private const string OBJECT_D = '30000000-0000-4000-8000-00000000000d';
    private const string TYPE = 'asset';

    public function testPreloadedAcesAreThoseTheRepositoryGivesForEachObject(): void
    {
        self::bootKernel();
        $repository = self::getRepository();

        $user = AccessControlEntryInterface::TYPE_USER_VALUE;
        $group = AccessControlEntryInterface::TYPE_GROUP_VALUE;
        $repository->updateOrCreateAce($user, self::USER, self::TYPE, self::OBJECT_A, PermissionInterface::VIEW);
        $repository->updateOrCreateAce($user, self::OTHER_USER, self::TYPE, self::OBJECT_A, PermissionInterface::EDIT);
        $repository->updateOrCreateAce($user, AccessControlEntryInterface::USER_WILDCARD, self::TYPE, self::OBJECT_A, PermissionInterface::VIEW);
        $repository->updateOrCreateAce($group, self::GROUP, self::TYPE, self::OBJECT_B, PermissionInterface::EDIT);
        $repository->updateOrCreateAce($group, self::OTHER_GROUP, self::TYPE, self::OBJECT_B, PermissionInterface::EDIT);
        // On every object of the type
        $repository->updateOrCreateAce($user, self::USER, self::TYPE, null, PermissionInterface::VIEW);
        $repository->updateOrCreateAce($user, self::USER, 'collection', self::OBJECT_C, PermissionInterface::VIEW);

        $objectIds = [self::OBJECT_A, self::OBJECT_B, self::OBJECT_C, self::OBJECT_D];
        $expected = [];
        foreach ($objectIds as $objectId) {
            $expected[$objectId] = self::getAceIds($repository, [self::GROUP], $objectId);
        }
        $this->assertCount(3, $expected[self::OBJECT_A]);
        $this->assertCount(2, $expected[self::OBJECT_B]);
        $this->assertCount(1, $expected[self::OBJECT_C]);

        $repository->preload(self::USER, [self::GROUP], self::TYPE, [self::OBJECT_A, self::OBJECT_B, self::OBJECT_C]);

        // Nothing is left to read in the database
        self::getEntityManager()->createQuery(sprintf('DELETE FROM %s a', AccessControlEntry::class))->execute();

        foreach ([self::OBJECT_A, self::OBJECT_B, self::OBJECT_C] as $objectId) {
            $this->assertSame($expected[$objectId], self::getAceIds($repository, [self::GROUP], $objectId));
        }
        $this->assertSame([], self::getAceIds($repository, [self::GROUP], self::OBJECT_D), 'An object that was not preloaded');
        $this->assertSame([], self::getAceIds($repository, [], self::OBJECT_B), 'Other groups');
        $this->assertSame([], $repository->getAces(self::OTHER_USER, [self::GROUP], self::TYPE, self::OBJECT_A), 'Another user');
        $this->assertSame([], $repository->getAces(self::USER, [self::GROUP], 'collection', self::OBJECT_A), 'Another type');

        $repository->reset();
        $this->assertSame([], self::getAceIds($repository, [self::GROUP], self::OBJECT_A));
    }

    public function testTheGroupsAreMatchedInAnyOrder(): void
    {
        self::bootKernel();
        $repository = self::getRepository();
        $repository->updateOrCreateAce(AccessControlEntryInterface::TYPE_GROUP_VALUE, self::OTHER_GROUP, self::TYPE, self::OBJECT_A, PermissionInterface::VIEW);

        $repository->preload(self::USER, [self::GROUP, self::OTHER_GROUP], self::TYPE, [self::OBJECT_A]);
        self::getEntityManager()->createQuery(sprintf('DELETE FROM %s a', AccessControlEntry::class))->execute();

        $this->assertCount(1, $repository->getAces(self::USER, [self::OTHER_GROUP, self::GROUP], self::TYPE, self::OBJECT_A));
    }

    public function testAnyChangeOfAnAceDropsWhatWasPreloaded(): void
    {
        self::bootKernel();
        $repository = self::getRepository();
        $user = AccessControlEntryInterface::TYPE_USER_VALUE;

        $repository->preload(self::USER, [], self::TYPE, [self::OBJECT_A]);
        $this->assertSame([], $repository->getAces(self::USER, [], self::TYPE, self::OBJECT_A));

        $repository->updateOrCreateAce($user, self::USER, self::TYPE, self::OBJECT_A, PermissionInterface::VIEW);
        $this->assertCount(1, $repository->getAces(self::USER, [], self::TYPE, self::OBJECT_A));

        $repository->preload(self::USER, [], self::TYPE, [self::OBJECT_A]);
        $repository->deleteAce($user, self::USER, self::TYPE, self::OBJECT_A);
        $this->assertSame([], $repository->getAces(self::USER, [], self::TYPE, self::OBJECT_A));
    }

    private static function getRepository(): PreloadedPermissionRepository
    {
        /** @var PreloadedPermissionRepository $repository */
        $repository = self::getService(PreloadedPermissionRepository::class);

        return $repository;
    }

    /**
     * @param string[] $groupIds
     *
     * @return string[]
     */
    private static function getAceIds(PreloadedPermissionRepository $repository, array $groupIds, string $objectId): array
    {
        $ids = array_map(
            static fn (AccessControlEntryInterface $ace): string => $ace->getId(),
            $repository->getAces(self::USER, $groupIds, self::TYPE, $objectId),
        );
        sort($ids);

        return $ids;
    }
}
