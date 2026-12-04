<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Attribute\Type\KeywordAttributeType;
use App\Entity\Basket\Basket;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Entity\Core\AssetPolicy\AssetPolicyUser;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Workspace;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Tests\Functional\AbstractSearchTestCase;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A user in several groups (see doc/tech/Databox/group-permissions.md): what the groups grant
 * adds up (ACEs, instance capabilities), what they restrict adds up too (attribute filter rules,
 * asset policies). Each case is checked on the asset read by ID and in the search.
 */
final class SeveralGroupsPermissionTest extends AbstractSearchTestCase
{
    private const string USER = KeycloakClientTestMock::USER_UID;
    private const string GROUP_A = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const string GROUP_B = 'bbbbbbbb-0000-4000-8000-000000000002';
    private const string GROUP_C = 'cccccccc-0000-4000-8000-000000000003';
    private const string GROUP_D = 'dddddddd-0000-4000-8000-000000000004';

    public function testAcesOfEachGroupAddUp(): void
    {
        $workspace = $this->createWorkspace(['ownerId' => 'ws_owner']);
        $this->grantGroupOnObject(self::GROUP_A, $workspace, PermissionInterface::VIEW);
        $this->grantGroupOnObject(self::GROUP_B, $workspace, PermissionInterface::VIEW | PermissionInterface::CHILD_EDIT);

        $collectionA = $this->createCollection(['workspace' => $workspace, 'name' => 'A']);
        $collectionB = $this->createCollection(['workspace' => $workspace, 'name' => 'B']);
        $this->grantGroupOnObject(self::GROUP_A, $collectionA, PermissionInterface::VIEW);
        $this->grantGroupOnObject(self::GROUP_B, $collectionB, PermissionInterface::VIEW);

        $inA = $this->createAsset(['workspace' => $workspace, 'name' => 'In A', 'collectionId' => $collectionA->getId()]);
        $inB = $this->createAsset(['workspace' => $workspace, 'name' => 'In B', 'collectionId' => $collectionB->getId()]);
        self::populateSearchIndices();
        $assets = ['In A' => $inA, 'In B' => $inB];

        $this->assertReadCodes($assets, ['In A' => 403, 'In B' => 403], []);
        $this->assertReadCodes($assets, ['In A' => 200, 'In B' => 403], [self::GROUP_A]);
        $this->assertReadCodes($assets, ['In A' => 403, 'In B' => 200], [self::GROUP_B]);
        $this->assertReadCodes($assets, ['In A' => 200, 'In B' => 200], [self::GROUP_A, self::GROUP_B]);

        $this->assertSearchFinds([], $assets, []);
        $this->assertSearchFinds(['In A'], $assets, [self::GROUP_A]);
        $this->assertSearchFinds(['In B'], $assets, [self::GROUP_B]);
        $this->assertSearchFinds(['In A', 'In B'], $assets, [self::GROUP_A, self::GROUP_B]);

        // Group A lets the user read the asset, group B lets them edit its attributes
        $this->assertFalse($this->getAsset($inA, [self::GROUP_A])['capabilities']['editAttributes']);
        $this->assertTrue($this->getAsset($inA, [self::GROUP_A, self::GROUP_B])['capabilities']['editAttributes']);
    }

    public function testAttributeFilterRulesOfEachGroupAllApply(): void
    {
        $workspace = $this->createWorkspace(['public' => true]);
        $assets = $this->createCategorizedAssets($workspace);

        $rules = self::getAttributeFilterManager();
        $rules->saveRule($workspace, [], [self::GROUP_A], 'category IN ("press", "internal")');
        $rules->saveRule($workspace, [], [self::GROUP_B], 'category IN ("internal", "legal")');
        // Disjoint conditions: the members of both groups see nothing
        $rules->saveRule($workspace, [], [self::GROUP_C], 'category = "press"');
        $rules->saveRule($workspace, [], [self::GROUP_D], 'category = "legal"');
        // Last: indexing clears the entity manager, which the rules are saved with
        self::populateSearchIndices();

        $cases = [
            'no group' => [[], ['Press', 'Internal', 'Legal']],
            'group A' => [[self::GROUP_A], ['Press', 'Internal']],
            'group B' => [[self::GROUP_B], ['Internal', 'Legal']],
            'groups A and B' => [[self::GROUP_A, self::GROUP_B], ['Internal']],
            'groups C and D' => [[self::GROUP_C, self::GROUP_D], []],
        ];
        foreach ($cases as $label => [$groups, $expected]) {
            $codes = [];
            foreach (array_keys($assets) as $name) {
                $codes[$name] = in_array($name, $expected, true) ? 200 : 403;
            }
            $this->assertReadCodes($assets, $codes, $groups, $label);
            $this->assertSearchFinds($expected, $assets, $groups, $label);
        }
    }

    public function testAssetPoliciesOfEachGroupAllApply(): void
    {
        $workspace = $this->createWorkspace(['public' => true]);
        $alpha = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Alpha', 'slug' => 'alpha']);
        $beta = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Beta', 'slug' => 'beta']);
        $asset = $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Asset',
            'public' => true,
            'attributes' => [
                ['definition' => $alpha, 'value' => 'Alpha value'],
                ['definition' => $beta, 'value' => 'Beta value'],
            ],
        ]);
        $this->hideAttributeFromGroup($workspace, $alpha, self::GROUP_A);
        $this->hideAttributeFromGroup($workspace, $beta, self::GROUP_B);
        self::populateSearchIndices();

        $cases = [
            'no group' => [[], ['Alpha value', 'Beta value']],
            'group A' => [[self::GROUP_A], ['Beta value']],
            'group B' => [[self::GROUP_B], ['Alpha value']],
            'groups A and B' => [[self::GROUP_A, self::GROUP_B], []],
        ];
        foreach ($cases as $label => [$groups, $visible]) {
            $read = $this->request('GET', '/assets/'.$asset->getId(), $groups);
            $this->assertSame(200, $read->getStatusCode(), $label);
            $search = $this->request('GET', '/assets', $groups, ['ids' => [$asset->getId()]]);
            $this->assertSame(200, $search->getStatusCode(), $label);

            foreach (['Alpha value', 'Beta value'] as $value) {
                $isVisible = in_array($value, $visible, true);
                foreach (['read' => $read, 'search' => $search] as $answer => $response) {
                    $this->assertSame(
                        $isVisible,
                        str_contains($response->getContent(), $value),
                        sprintf('%s, %s: "%s" should %s', $label, $answer, $value, $isVisible ? 'be visible' : 'be hidden'),
                    );
                }
            }
        }
    }

    public function testInstanceCapabilitiesOfEachGroupAddUp(): void
    {
        $permissionManager = self::getPermissionManager();
        $permissionManager->updateOrCreateAce(AccessControlEntryInterface::TYPE_GROUP_VALUE, self::GROUP_A, Workspace::OBJECT_TYPE, null, 0, [DataboxExtraPermissionInterface::PERM_CREATE_WORKSPACE]);
        $permissionManager->updateOrCreateAce(AccessControlEntryInterface::TYPE_GROUP_VALUE, self::GROUP_B, Basket::OBJECT_TYPE, null, 0, [DataboxExtraPermissionInterface::PERM_SHARE_BASKET]);

        $capabilities = fn (array $groups): array => array_keys(array_filter($this->request('GET', '/capabilities', $groups)->toArray()));

        $this->assertSame([], $capabilities([]));
        $this->assertSame(['createWorkspace'], $capabilities([self::GROUP_A]));
        $this->assertSame(['shareBasket'], $capabilities([self::GROUP_B]));
        $this->assertSame(['createWorkspace', 'shareBasket'], $capabilities([self::GROUP_A, self::GROUP_B]));
    }

    /**
     * @return array<string, Asset>
     */
    private function createCategorizedAssets(Workspace $workspace): array
    {
        $definition = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Category',
            'slug' => 'category',
            'type' => KeywordAttributeType::NAME,
        ]);

        $assets = [];
        foreach (['Press' => 'press', 'Internal' => 'internal', 'Legal' => 'legal'] as $name => $category) {
            $assets[$name] = $this->createAsset([
                'workspace' => $workspace,
                'name' => $name,
                'public' => true,
                'attributes' => [['definition' => $definition, 'value' => $category]],
            ]);
        }

        return $assets;
    }

    private function hideAttributeFromGroup(Workspace $workspace, AttributeDefinition $definition, string $groupId): void
    {
        $policy = new AssetPolicy();
        $policy->setWorkspace($workspace);
        $policy->setOwnerId('ws_owner');
        $policy->setName('Hide '.$definition->getSlug());
        $policy->setConditions([]);
        $policy->setActions([[
            'action' => AssetPolicyManager::ACTION_HIDE_ATTRIBUTE,
            'definitionId' => $definition->getId(),
        ]]);
        $target = new AssetPolicyUser();
        $target->setPolicy($policy);
        $target->setUserType(AssetPolicyUser::TYPE_GROUP);
        $target->setUserId($groupId);
        $policy->getUsers()->add($target);

        $em = self::getEntityManager();
        $em->persist($policy);
        $em->flush();
    }

    /**
     * @param string[] $groups the groups of the token
     */
    private function request(string $method, string $uri, array $groups, array $query = []): ResponseInterface
    {
        return static::createClient()->request($method, $uri, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(self::USER, groups: $groups),
            ],
            'query' => $query,
        ]);
    }

    /**
     * @param string[] $groups
     */
    private function getAsset(Asset $asset, array $groups): array
    {
        $response = $this->request('GET', '/assets/'.$asset->getId(), $groups);
        $this->assertSame(200, $response->getStatusCode());

        return $response->toArray();
    }

    /**
     * @param array<string, Asset> $assets
     * @param array<string, int>   $expectedCodes response code by asset name
     * @param string[]             $groups
     */
    private function assertReadCodes(array $assets, array $expectedCodes, array $groups, string $message = ''): void
    {
        $codes = [];
        foreach (array_keys($expectedCodes) as $name) {
            $codes[$name] = $this->request('GET', '/assets/'.$assets[$name]->getId(), $groups)->getStatusCode();
        }

        $this->assertSame($expectedCodes, $codes, $message);
    }

    /**
     * @param string[]             $expectedNames
     * @param array<string, Asset> $assets
     * @param string[]             $groups
     */
    private function assertSearchFinds(array $expectedNames, array $assets, array $groups, string $message = ''): void
    {
        $names = array_flip(array_map(static fn (Asset $asset): string => $asset->getId(), $assets));
        $response = $this->request('GET', '/assets', $groups, [
            'ids' => array_values(array_map(static fn (Asset $asset): string => $asset->getId(), $assets)),
        ]);
        $this->assertSame(200, $response->getStatusCode(), $message);

        $found = array_map(static fn (array $item): string => $names[$item['id']], $response->toArray()['member']);
        $this->assertEqualsCanonicalizing($expectedNames, $found, $message);
    }
}
