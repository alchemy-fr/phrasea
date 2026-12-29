<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Entity\Core\AssetPolicy\AssetPolicyUser;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\Attribute;
use App\Entity\Core\Collection;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;

/**
 * POST /assets/copy: an asset policy hides renditions and attributes of the assets of a
 * collection, which the copy leaves: what the policy hides from the user is not copied.
 */
final class AssetCopyPolicyTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use RenditionTestTrait;

    public function testACopyLeavesOutWhatAnAssetPolicyHidesFromTheUser(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createOwnedWorkspace('custom_owner');
        $restricted = $this->createCollection(['workspace' => $workspace, 'name' => 'Restricted']);
        $destination = $this->createCollection(['workspace' => $workspace, 'name' => 'Open']);
        foreach ([self::OWNER, self::OTHER] as $userId) {
            $this->addUserOnWorkspace($userId, $workspace->getId());
            $this->grantUserOnObject($userId, $destination, PermissionInterface::VIEW | PermissionInterface::CHILD_VIEW | PermissionInterface::CHILD_CREATE);
        }

        $shownAttribute = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Shown']);
        $hiddenAttribute = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Hidden']);
        $asset = $this->createAsset([
            'workspace' => $workspace,
            'collectionId' => $restricted->getId(),
            'attributes' => [
                ['definition' => $shownAttribute, 'value' => 'shown'],
                ['definition' => $hiddenAttribute, 'value' => 'hidden'],
            ],
        ]);
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);

        $renditionPolicy = $this->createRenditionPolicy($workspace, 'Open to all');
        $shownRendition = $this->createRenditionDefinition($workspace, $renditionPolicy, 'shown');
        $hiddenRendition = $this->createRenditionDefinition($workspace, $renditionPolicy, 'hidden');
        $this->createAssetRendition($asset, $shownRendition, $this->createFile($workspace));
        $this->createAssetRendition($asset, $hiddenRendition, $this->createFile($workspace));

        $policy = new AssetPolicy();
        $policy->setWorkspace($workspace);
        $policy->setOwnerId('custom_owner');
        $policy->setName('Restricted collection');
        $policy->setEnabled(true);
        $policy->setConditions([['field' => AssetPolicyManager::CONDITION_COLLECTION, 'operator' => '=', 'value' => $restricted->getId()]]);
        $policy->setActions([
            ['action' => AssetPolicyManager::ACTION_HIDE_RENDITION, 'definitionId' => $hiddenRendition->getId()],
            ['action' => AssetPolicyManager::ACTION_HIDE_ATTRIBUTE, 'definitionId' => $hiddenAttribute->getId()],
        ]);
        $policyUser = new AssetPolicyUser();
        $policyUser->setPolicy($policy);
        $policyUser->setUserType(AssetPolicyUser::TYPE_USER);
        $policyUser->setUserId(self::OWNER);
        $policy->getUsers()->add($policyUser);
        $em->persist($policy);
        $em->flush();

        $copy = $this->copy($asset, $destination, self::OWNER);
        $this->assertSame(['shown'], $this->getRenditionNames($copy));
        $this->assertSame(['shown'], $this->getAttributeValues($copy));

        // The policy does not apply to this user
        $copy = $this->copy($asset, $destination, self::OTHER);
        $this->assertSame(['hidden', 'shown'], $this->getRenditionNames($copy));
        $this->assertSame(['hidden', 'shown'], $this->getAttributeValues($copy));
    }

    private function copy(Asset $asset, Collection $destination, string $userId): Asset
    {
        $this->request('POST', '/assets/copy', $userId, [
            'ids' => [$asset->getId()],
            'destination' => '/collections/'.$destination->getId(),
            'withAttributes' => true,
        ]);
        $this->assertResponseStatusCodeSame(204);

        $em = self::getEntityManager();
        $em->clear();
        $copies = $em->getRepository(Asset::class)->findBy(['ownerId' => $userId, 'referenceCollection' => $destination->getId()]);
        $this->assertCount(1, $copies);

        return $copies[0];
    }

    /**
     * @return list<string>
     */
    private function getRenditionNames(Asset $asset): array
    {
        $names = array_map(
            static fn (AssetRendition $rendition): string => (string) $rendition->getDefinition()?->getName(),
            self::getEntityManager()->getRepository(AssetRendition::class)->findBy(['asset' => $asset->getId()]),
        );
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function getAttributeValues(Asset $asset): array
    {
        $values = array_map(
            static fn (Attribute $attribute): string => (string) $attribute->getValue(),
            self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $asset->getId()]),
        );
        sort($values);

        return $values;
    }
}
