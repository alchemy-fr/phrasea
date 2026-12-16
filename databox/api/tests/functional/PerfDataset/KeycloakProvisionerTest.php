<?php

declare(strict_types=1);

namespace App\Tests\Functional\PerfDataset;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\PerfDataset\DatasetConfig;
use App\PerfDataset\KeycloakProvisioner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class KeycloakProvisionerTest extends KernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        KeycloakClientTestMock::resetGroups();
        KeycloakClientTestMock::resetUsers();
    }

    #[\Override]
    protected function tearDown(): void
    {
        KeycloakClientTestMock::resetGroups();
        KeycloakClientTestMock::resetUsers();
        parent::tearDown();
    }

    public function testUsersAndGroupsAreCreatedOnceAndFoundAgain(): void
    {
        $provisioner = self::getContainer()->get(KeycloakProvisioner::class);
        $progress = 0;

        $accounts = $provisioner->provision(6, 3, 'perf-', 'secret', static function () use (&$progress): void {
            ++$progress;
        });

        $this->assertSame(9, $progress);
        $this->assertSame(['perf-owner', 'perf-user-001', 'perf-user-002', 'perf-user-003', 'perf-user-004', 'perf-user-005'], array_column($accounts['users'], 'username'));
        $this->assertSame(['perf-admins', 'perf-editors', 'perf-contributors'], array_column($accounts['groups'], 'name'));
        $this->assertCount(6, array_unique(array_column($accounts['users'], 'id')));
        $this->assertSame(array_column($accounts['groups'], 'id'), array_keys(KeycloakClientTestMock::$createdGroups));

        $created = KeycloakClientTestMock::$createdUsers;
        $this->assertSame(array_column($accounts['users'], 'id'), array_keys($created));
        $owner = $created[$accounts['users'][0]['id']];
        $this->assertSame('perf-owner@phrasea.local', $owner['email']);
        $this->assertTrue($owner['enabled']);
        // A password that is not temporary: the account can be used by a load test right away
        $this->assertSame([['type' => 'password', 'value' => 'secret', 'temporary' => false]], $owner['credentials']);

        $memberships = [];
        foreach (KeycloakClientTestMock::$groupWrites as $write) {
            if (1 === preg_match('#/users/([^/]+)/groups/([^/]+)$#', $write['path'], $match)) {
                $memberships[$match[1]][] = $match[2];
            }
        }
        foreach ($accounts['users'] as $index => $user) {
            $expected = array_map(static fn (int $group): string => $accounts['groups'][$group]['id'], DatasetConfig::groupIndexesOfUser($index, 3));
            $this->assertSame($expected, $memberships[$user['id']] ?? [], $user['username']);
        }

        // A second run finds the same accounts instead of failing on the existing ones
        $again = $provisioner->provision(6, 3, 'perf-', null);

        $this->assertSame($accounts, $again);
        $this->assertCount(6, KeycloakClientTestMock::$createdUsers);
        $this->assertCount(3, KeycloakClientTestMock::$createdGroups);
    }

    public function testSyntheticAccountsNeedNoKeycloak(): void
    {
        $accounts = KeycloakProvisioner::synthetic(5, 2, 'perf-', 3);

        $this->assertSame(KeycloakProvisioner::synthetic(5, 2, 'perf-', 3), $accounts);
        $this->assertNotSame(KeycloakProvisioner::synthetic(5, 2, 'perf-', 4)['users'][0]['id'], $accounts['users'][0]['id']);
        $this->assertSame([], KeycloakClientTestMock::$createdUsers);
        foreach ([...$accounts['users'], ...$accounts['groups']] as $account) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/', $account['id']);
        }
    }
}
