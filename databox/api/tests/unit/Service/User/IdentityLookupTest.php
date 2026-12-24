<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\User;

use Alchemy\AuthBundle\Repository\GroupRepositoryInterface;
use Alchemy\AuthBundle\Repository\UserRepositoryInterface;
use App\Service\User\IdentityLookup;
use App\Service\User\IdentityUnavailableException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class IdentityLookupTest extends TestCase
{
    private const array ALICE = ['id' => 'alice-id', 'username' => 'alice'];

    public function testTheIdentityProviderIsNotCalledAgainAfterAFailure(): void
    {
        $failure = new HttpException(401, 'Unauthorized');
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->expects($this->once())->method('getUser')->with('alice-id')->willThrowException($failure);
        $userRepository->expects($this->never())->method('getUsersByIds');
        $groupRepository = $this->createMock(GroupRepositoryInterface::class);
        $groupRepository->expects($this->never())->method('getGroup');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Unauthorized'),
            ['exception' => $failure],
        );

        $lookup = new IdentityLookup($userRepository, $groupRepository, $logger);

        try {
            $lookup->getUser('alice-id');
            $this->fail('The failure of the identity provider was not reported');
        } catch (IdentityUnavailableException $e) {
            $this->assertSame($failure, $e->getPrevious());
        }

        foreach ([
            fn () => $lookup->getUser('bob-id'),
            fn () => $lookup->getUsersByIds(['alice-id', 'bob-id']),
            fn () => $lookup->getGroup('group-id'),
        ] as $call) {
            try {
                $call();
                $this->fail('The identity provider was expected to stay unavailable');
            } catch (IdentityUnavailableException $e) {
                $this->assertNull($e->getPrevious());
            }
        }
    }

    public function testATransportErrorMakesTheIdentityProviderUnavailable(): void
    {
        $groupRepository = $this->createStub(GroupRepositoryInterface::class);
        $groupRepository->method('getGroup')->willThrowException(new TransportException('Connection refused'));

        $lookup = new IdentityLookup($this->createStub(UserRepositoryInterface::class), $groupRepository, new NullLogger());

        $this->expectException(IdentityUnavailableException::class);
        $lookup->getGroup('group-id');
    }

    public function testTheIdentityProviderIsCalledAgainAfterAReset(): void
    {
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->expects($this->exactly(2))->method('getUsersByIds')->with(['alice-id'])->willReturnOnConsecutiveCalls(
            $this->throwException(new HttpException(503, 'Service Unavailable')),
            ['alice-id' => self::ALICE],
        );

        $lookup = new IdentityLookup($userRepository, $this->createStub(GroupRepositoryInterface::class), new NullLogger());

        try {
            $lookup->getUsersByIds(['alice-id']);
            $this->fail('The failure of the identity provider was not reported');
        } catch (IdentityUnavailableException) {
        }

        $lookup->reset();

        $this->assertSame(['alice-id' => self::ALICE], $lookup->getUsersByIds(['alice-id']));
    }

    public function testAnUnexpectedExceptionIsNotAnUnavailableIdentityProvider(): void
    {
        $bug = new \LogicException('Bug');
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->expects($this->exactly(2))->method('getUser')->willReturnOnConsecutiveCalls(
            $this->throwException($bug),
            self::ALICE,
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $lookup = new IdentityLookup($userRepository, $this->createStub(GroupRepositoryInterface::class), $logger);

        $thrown = null;
        try {
            $lookup->getUser('alice-id');
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertSame($bug, $thrown);
        $this->assertSame(self::ALICE, $lookup->getUser('alice-id'));
    }
}
