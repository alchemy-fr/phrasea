<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Mapper\Output;

use Alchemy\AuthBundle\Repository\GroupRepositoryInterface;
use Alchemy\AuthBundle\Repository\UserRepositoryInterface;
use App\Api\Mapper\Output\GroupOutputTrait;
use App\Api\Mapper\Output\UserOutputTrait;
use App\Api\Model\Output\GroupOutput;
use App\Api\Model\Output\UserOutput;
use App\Service\User\IdentityLookup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The users and groups of an output are labels: they never prevent the output from being built.
 */
final class UserOutputTraitTest extends TestCase
{
    public function testAUserIsNamedAfterTheIdentityProvider(): void
    {
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getUser')->willReturn(['id' => 'alice-id', 'username' => 'alice', 'firstName' => 'Alice', 'lastName' => 'Liddell']);
        $groupRepository = $this->createStub(GroupRepositoryInterface::class);
        $groupRepository->method('getGroup')->willReturn(['id' => 'group-id', 'name' => 'Editors']);
        $mapper = $this->createMapper($userRepository, $groupRepository);

        $user = $mapper->user('alice-id');
        $this->assertSame('alice-id', $user->id);
        $this->assertSame('alice', $user->username);
        $this->assertSame('Alice Liddell', $user->displayName);
        $this->assertFalse($user->removed);

        $group = $mapper->group('group-id');
        $this->assertSame('group-id', $group->id);
        $this->assertSame('Editors', $group->name);
        $this->assertFalse($group->removed);

        $this->assertNull($mapper->user(null));
        $this->assertNull($mapper->group(null));
    }

    public function testAUserAndAGroupAreNamedByTheirIdentifierWhenTheIdentityProviderIsUnavailable(): void
    {
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->expects($this->once())->method('getUser')->willThrowException(new HttpException(401, 'Unauthorized'));
        $groupRepository = $this->createMock(GroupRepositoryInterface::class);
        $groupRepository->expects($this->never())->method('getGroup');
        $mapper = $this->createMapper($userRepository, $groupRepository);

        foreach (['alice-id', 'bob-id'] as $userId) {
            $user = $mapper->user($userId);
            $this->assertSame($userId, $user->id);
            $this->assertSame($userId, $user->username);
            $this->assertSame($userId, $user->displayName);
            $this->assertFalse($user->removed);
        }

        $group = $mapper->group('group-id');
        $this->assertSame('group-id', $group->id);
        $this->assertSame('group-id', $group->name);
        $this->assertFalse($group->removed);
    }

    public function testAnUnknownUserOrGroupIsMarkedAsRemoved(): void
    {
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getUser')->willReturn(null);
        $groupRepository = $this->createStub(GroupRepositoryInterface::class);
        $groupRepository->method('getGroup')->willReturn(null);
        $mapper = $this->createMapper($userRepository, $groupRepository);

        $user = $mapper->user('gone-id');
        $this->assertSame('gone-id', $user->id);
        $this->assertSame('User not found', $user->username);
        $this->assertSame('User not found', $user->displayName);
        $this->assertTrue($user->removed);

        $group = $mapper->group('gone-id');
        $this->assertSame('gone-id', $group->id);
        $this->assertSame('Group not found', $group->name);
        $this->assertTrue($group->removed);
    }

    private function createMapper(UserRepositoryInterface $userRepository, GroupRepositoryInterface $groupRepository): UserAndGroupMapper
    {
        $identityLookup = new IdentityLookup($userRepository, $groupRepository, new NullLogger());

        $mapper = new UserAndGroupMapper();
        $mapper->setIdentityLookup($identityLookup);
        $mapper->setGroupIdentityLookup($identityLookup);

        return $mapper;
    }
}

final class UserAndGroupMapper
{
    use UserOutputTrait;
    use GroupOutputTrait;

    public function user(?string $userId): ?UserOutput
    {
        return $this->transformUser($userId);
    }

    public function group(?string $groupId): ?GroupOutput
    {
        return $this->transformGroup($groupId);
    }
}
