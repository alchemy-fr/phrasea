<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use Alchemy\AuthBundle\Client\KeycloakClient;
use Alchemy\AuthBundle\Client\ServiceAccountClient;
use Alchemy\AuthBundle\Repository\UserRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * A user is read once from the shared cache per request, however often it is asked for.
 */
final class UserRepositoryTest extends TestCase
{
    private const array ALICE = ['id' => 'alice-id', 'username' => 'alice'];

    private UserRepository $repository;
    private CountingCache $sharedCache;

    protected function setUp(): void
    {
        $this->sharedCache = new CountingCache();

        // The shared cache holds every user asked for: Keycloak is never reached
        $this->repository = new UserRepository(
            new \ReflectionClass(ServiceAccountClient::class)->newInstanceWithoutConstructor(),
            new \ReflectionClass(KeycloakClient::class)->newInstanceWithoutConstructor(),
            $this->sharedCache,
        );
    }

    public function testAUserIsReadOnceFromTheSharedCache(): void
    {
        $this->sharedCache->store('u_alice-id', self::ALICE);
        $this->sharedCache->store('u_gone-id', null);

        foreach ([1, 2, 3] as $ignored) {
            $this->assertSame(self::ALICE, $this->repository->getUser('alice-id'));
            $this->assertNull($this->repository->getUser('gone-id'));
        }

        $this->assertSame(['u_alice-id' => 1, 'u_gone-id' => 1], $this->sharedCache->reads);
    }

    public function testTheNextRequestReadsTheSharedCacheAgain(): void
    {
        $this->sharedCache->store('u_alice-id', self::ALICE);
        $this->repository->getUser('alice-id');

        $renamed = [...self::ALICE, 'username' => 'alice.liddell'];
        $this->sharedCache->store('u_alice-id', $renamed);
        $this->assertSame(self::ALICE, $this->repository->getUser('alice-id'));

        $this->repository->reset();
        $this->assertSame($renamed, $this->repository->getUser('alice-id'));
        $this->assertSame(['u_alice-id' => 2], $this->sharedCache->reads);
    }

    public function testTheUsersReadTogetherAreNotReadAgainOneByOne(): void
    {
        $this->sharedCache->store('ubid_1_'.md5('alice-id'), ['alice-id' => self::ALICE]);

        $this->assertSame(['alice-id' => self::ALICE], $this->repository->getUsersByIds(['alice-id']));
        $this->assertSame(self::ALICE, $this->repository->getUser('alice-id'));
        $this->assertArrayNotHasKey('u_alice-id', $this->sharedCache->reads);
    }
}

/**
 * Stands for the shared cache pool, counting the reads of each key.
 */
final class CountingCache extends ArrayAdapter
{
    /**
     * @var array<string, int>
     */
    public array $reads = [];

    public function store(string $key, mixed $value): void
    {
        $this->save($this->getItem($key)->set($value));
    }

    /**
     * @param array<mixed>|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        $this->reads[$key] = ($this->reads[$key] ?? 0) + 1;

        return parent::get($key, $callback, $beta, $metadata);
    }
}
