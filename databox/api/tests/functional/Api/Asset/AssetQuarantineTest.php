<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use App\Entity\Core\Asset;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Log\AuditLog;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Model\AuditLogActionEnum;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * Quarantine resolution: POST /assets/{id}/quarantine-bypass,
 * GET /assets/{id}/duplicates, POST /assets/{id}/add-as-version,
 * POST /assets/{id}/quarantine-rerun-analysis and
 * POST /assets/{id}/quarantine-accept-detected-type.
 *
 * The workspace is owned by OTHER_USER_UID (who may bypass the quarantine);
 * USER_UID is a member owning the quarantined asset.
 */
final class AssetQuarantineTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use QuarantineTestTrait;

    public function testWorkspaceOwnerBypassesTheQuarantine(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined, $file] = $this->createQuarantinedAsset($workspace);

        $data = $this->request('POST', '/assets/'.$quarantined->getId().'/quarantine-bypass', self::OTHER)->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame(AssetStatusEnum::Accepted->value, $data['status']);
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($quarantined->getId())->getStatus());

        $file = self::getEntityManager()->find(File::class, $file->getId());
        $this->assertSame(File::ANALYSIS_BYPASSED, $file->getAnalysis()->toArray()['status']);
        $this->assertTrue($file->isAccepted());
    }

    public function testBypassIsAWorkspacePermission(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined] = $this->createQuarantinedAsset($workspace);

        // The owner of the asset sees it, but cannot accept it
        $this->request('POST', '/assets/'.$quarantined->getId().'/quarantine-bypass', self::OWNER);
        $this->assertResponseStatusCodeSame(403);

        $this->request('POST', '/assets/'.$quarantined->getId().'/quarantine-bypass', null);
        $this->assertResponseStatusCodeSame(401);

        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($quarantined->getId())->getStatus());
    }

    public function testBypassGrantedThroughWorkspaceMetadata(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        $quarantined = $this->createQuarantinedAsset($workspace, ['ownerId' => self::OTHER, 'privacy' => WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE])[0];
        $uri = '/assets/'.$quarantined->getId().'/quarantine-bypass';

        // A member reading the workspace does not even see the quarantined asset
        $this->request('POST', $uri, self::OWNER);
        $this->assertResponseStatusCodeSame(403);

        // Seeing the quarantine is not enough...
        $this->grantWorkspaceMetadata($workspace, [DataboxExtraPermissionInterface::PERM_QUARANTINE]);
        $data = $this->request('GET', '/assets/'.$quarantined->getId(), self::OWNER)->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['capabilities']['bypassQuarantine']);
        $this->request('POST', $uri, self::OWNER);
        $this->assertResponseStatusCodeSame(403);

        // ...the bypass must be granted too
        $this->grantWorkspaceMetadata($workspace, [
            DataboxExtraPermissionInterface::PERM_QUARANTINE,
            DataboxExtraPermissionInterface::PERM_QUARANTINE_BY_PASS,
        ]);
        $data = $this->request('GET', '/assets/'.$quarantined->getId(), self::OWNER)->toArray();
        $this->assertTrue($data['capabilities']['bypassQuarantine']);
        $this->request('POST', $uri, self::OWNER);
        $this->assertResponseIsSuccessful();
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($quarantined->getId())->getStatus());
    }

    public function testBypassAnAssetWithoutSource(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        $asset = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setStatus(AssetStatusEnum::Pending);
        self::getEntityManager()->flush();

        $this->request('POST', '/assets/'.$asset->getId().'/quarantine-bypass', self::OTHER);
        $this->assertResponseIsSuccessful();
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($asset->getId())->getStatus());
    }

    public function testDuplicatesOfAQuarantinedAsset(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined, $file] = $this->createQuarantinedAsset($workspace);
        $duplicate = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER, 'name' => 'Original']);
        $unreadable = $this->createAssetWithSource($workspace, ['ownerId' => self::ADMIN]);
        $trashed = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER, 'deleted' => true]);
        $this->linkDuplicate($file, $duplicate->getSource(), 'checksum');
        $this->linkDuplicate($file, $duplicate->getSource(), 'doc_unique_id');
        $this->linkDuplicate($file, $unreadable->getSource(), 'checksum');
        $this->linkDuplicate($file, $trashed->getSource(), 'checksum');

        $data = $this->request('GET', '/assets/'.$quarantined->getId().'/duplicates', self::OWNER)->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $data['duplicates']);
        $this->assertSame($duplicate->getId(), $data['duplicates'][0]['asset']['id']);
        $this->assertSame('Original', $data['duplicates'][0]['asset']['name']);
        $this->assertEqualsCanonicalizing(['checksum', 'doc_unique_id'], $data['duplicates'][0]['analyzers']);

        // The workspace owner reads every duplicate but the trashed one
        $data = $this->request('GET', '/assets/'.$quarantined->getId().'/duplicates', self::OTHER)->toArray();
        $this->assertEqualsCanonicalizing(
            [$duplicate->getId(), $unreadable->getId()],
            array_map(fn (array $d): string => $d['asset']['id'], $data['duplicates']),
        );
    }

    public function testDuplicatesAccess(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined] = $this->createQuarantinedAsset($workspace);
        $withoutSource = $this->createAsset(['ownerId' => self::OWNER]);

        $data = $this->request('GET', '/assets/'.$withoutSource->getId().'/duplicates', self::OWNER)->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $data['duplicates']);

        $this->request('GET', '/assets/'.$quarantined->getId().'/duplicates', null);
        $this->assertResponseStatusCodeSame(401);

        $this->request('GET', '/assets/7b2d1d6e-0f9a-4b1c-9c41-1f0d6d0c2f11/duplicates', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAddAsVersionMergesTheQuarantinedAssetIntoItsDuplicate(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined, $file] = $this->createQuarantinedAsset($workspace);
        $target = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER]);
        $previousSourceId = $target->getSource()->getId();

        $data = $this->request('POST', '/assets/'.$quarantined->getId().'/add-as-version', self::OTHER, [
            'targetAssetId' => $target->getId(),
        ])->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame($target->getId(), $data['id']);
        $this->assertSame($file->getId(), $data['source']['file']['id']);

        // The quarantined asset is gone, its file became the new source of the target
        $this->assertNull($this->reloadAsset($quarantined->getId()));
        $target = $this->reloadAsset($target->getId());
        $this->assertSame($file->getId(), $target->getSource()->getId());
        $versions = self::getEntityManager()->getRepository(AssetFileVersion::class)->findBy(['asset' => $target->getId()]);
        $this->assertCount(1, $versions);
        $this->assertSame($previousSourceId, $versions[0]->getFile()->getId());
    }

    public function testAddAsVersionPermissions(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined] = $this->createQuarantinedAsset($workspace);
        $notEditable = $this->createAssetWithSource($workspace, ['ownerId' => self::OTHER]);
        $editable = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER]);
        $uri = '/assets/'.$quarantined->getId().'/add-as-version';

        // Bypassing the quarantine is required on the quarantined asset
        $this->request('POST', $uri, self::OWNER, ['targetAssetId' => $editable->getId()]);
        $this->assertResponseStatusCodeSame(403);

        // ...and editing the target asset
        $this->grantWorkspaceMetadata($workspace, [
            DataboxExtraPermissionInterface::PERM_QUARANTINE,
            DataboxExtraPermissionInterface::PERM_QUARANTINE_BY_PASS,
        ]);
        $this->request('POST', $uri, self::OWNER, ['targetAssetId' => $notEditable->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->reloadAsset($quarantined->getId()));

        $this->request('POST', $uri, self::OWNER, ['targetAssetId' => $editable->getId()]);
        $this->assertResponseIsSuccessful();
    }

    public function testAddAsVersionValidation(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        $otherWorkspace = $this->createAnotherWorkspace('second-ws', self::OTHER);
        [$quarantined] = $this->createQuarantinedAsset($workspace);
        $withoutSource = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $withoutSource->setStatus(AssetStatusEnum::Quarantined);
        $target = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER]);
        $foreignTarget = $this->createAssetWithSource($otherWorkspace, ['ownerId' => self::OTHER, 'workspace' => $otherWorkspace]);

        $this->request('POST', '/assets/'.$quarantined->getId().'/add-as-version', self::OTHER, []);
        $this->assertResponseStatusCodeSame(422);

        $response = $this->request('POST', '/assets/'.$quarantined->getId().'/add-as-version', self::OTHER, [
            'targetAssetId' => $foreignTarget->getId(),
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('not in the same workspace', $this->errorMessage($response));

        $response = $this->request('POST', '/assets/'.$withoutSource->getId().'/add-as-version', self::OTHER, [
            'targetAssetId' => $target->getId(),
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('no source file', $this->errorMessage($response));

        $this->assertNotNull($this->reloadAsset($quarantined->getId()));
    }

    public function testAddAsVersionToAnUnknownTarget(): void
    {
        $this->markTestIncomplete('BUG: AddAsAssetVersionProcessor resolves targetAssetId with DoctrineUtil::findStrict() without $throw404, whose \\InvalidArgumentException is answered as a 500 instead of a 404/400 (src/Api/Processor/AddAsAssetVersionProcessor.php:46).');

        // @phpstan-ignore deadCode.unreachable (reproduction of the bug, runs once it is fixed)
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined] = $this->createQuarantinedAsset($workspace);

        $this->request('POST', '/assets/'.$quarantined->getId().'/add-as-version', self::OTHER, [
            'targetAssetId' => '7b2d1d6e-0f9a-4b1c-9c41-1f0d6d0c2f11',
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertNotNull($this->reloadAsset($quarantined->getId()));
    }

    public function testRerunTheAnalysisOfAQuarantinedAsset(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$quarantined] = $this->createQuarantinedAsset($workspace);

        // The owner of the asset reviews its quarantine
        $data = $this->request('POST', '/assets/'.$quarantined->getId().'/quarantine-rerun-analysis', self::OWNER)->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame($quarantined->getId(), $data['id']);
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($quarantined->getId())->getStatus(), 'nothing is bypassed');
        $log = $this->findLog(AuditLogActionEnum::AssetQuarantineAnalysisRerun, $quarantined->getId());
        $this->assertTrue($log->getData()['ingestDispatched'] ?? null, 'no ingest ran yet: a new one is started');
    }

    public function testRerunTheAnalysisRequiresTheQuarantine(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        [$notMine] = $this->createQuarantinedAsset($workspace, ['ownerId' => self::OTHER]);
        $accepted = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER]);
        $withoutSource = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $withoutSource->setStatus(AssetStatusEnum::Quarantined);
        self::getEntityManager()->flush();

        $this->request('POST', '/assets/'.$notMine->getId().'/quarantine-rerun-analysis', self::OWNER);
        $this->assertResponseStatusCodeSame(403);

        $this->request('POST', '/assets/'.$notMine->getId().'/quarantine-rerun-analysis', null);
        $this->assertResponseStatusCodeSame(401);

        $response = $this->request('POST', '/assets/'.$accepted->getId().'/quarantine-rerun-analysis', self::OWNER);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('not_quarantined', $this->errorMessage($response));

        $response = $this->request('POST', '/assets/'.$withoutSource->getId().'/quarantine-rerun-analysis', self::OWNER);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('no_source', $this->errorMessage($response));

        $this->request('POST', '/assets/7b2d1d6e-0f9a-4b1c-9c41-1f0d6d0c2f11/quarantine-rerun-analysis', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAcceptTheDetectedType(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        $this->removeContentCheck($workspace);
        $quarantined = $this->createRejectedAsset($workspace, 'image/jpeg', 'image/png');
        $notBypassable = $this->createRejectedAsset($workspace, 'image/jpeg', 'image/png');

        // Lifting a refusal no content check can review is a bypass
        $response = $this->request('POST', '/assets/'.$notBypassable->getId().'/quarantine-accept-detected-type', self::OWNER);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('forbidden', $this->errorMessage($response));
        $this->assertTrue($this->reloadAsset($notBypassable->getId())->getSource()->isContentRejected());
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($notBypassable->getId())->getStatus());

        $data = $this->request('POST', '/assets/'.$quarantined->getId().'/quarantine-accept-detected-type', self::OTHER)->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame($quarantined->getId(), $data['id']);
        $file = $this->reloadAsset($quarantined->getId())->getSource();
        $this->assertSame('image/png', $file->getType());
        $this->assertSame('photo.png', $file->getOriginalName());
        $this->assertSame('png', $file->getExtension());

        // The workspace checks no content any more: the refusal is lifted, and nothing else refuses the file
        $this->assertFalse($file->isContentRejected());
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($quarantined->getId())->getStatus());

        $this->assertSame(
            ['from' => 'image/jpeg', 'to' => 'image/png', 'fileName' => 'photo.jpg'],
            $this->findLog(AuditLogActionEnum::AssetDetectedTypeAccepted, $quarantined->getId())->getData(),
        );
    }

    public function testAcceptTheDetectedTypeOfARefusedContentOnly(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        $notMine = $this->createRejectedAsset($workspace, 'image/jpeg', 'image/png', self::OTHER);
        $sameType = $this->createRejectedAsset($workspace, 'image/png', 'Image/PNG');
        $noDetectedType = $this->createRejectedAsset($workspace, 'image/jpeg', null);
        [$analysisFailed, $file] = $this->createQuarantinedAsset($workspace);
        $file = self::getEntityManager()->find(File::class, $file->getId());
        $file->setDetectedType('image/png');
        self::getEntityManager()->flush();
        $accepted = $this->createAssetWithSource($workspace, ['ownerId' => self::OWNER]);

        $this->request('POST', '/assets/'.$notMine->getId().'/quarantine-accept-detected-type', self::OWNER);
        $this->assertResponseStatusCodeSame(403);

        foreach ([
            [$sameType, 'no_detected_type'],
            [$noDetectedType, 'no_detected_type'],
            [$analysisFailed, 'no_detected_type'],
            [$accepted, 'not_quarantined'],
        ] as [$asset, $reason]) {
            $response = $this->request('POST', '/assets/'.$asset->getId().'/quarantine-accept-detected-type', self::OWNER);
            $this->assertResponseStatusCodeSame(400);
            $this->assertStringContainsString($reason, $this->errorMessage($response));
        }

        $this->assertSame('image/png', $this->reloadAsset($sameType->getId())->getSource()->getType());
        $this->assertSame('image/jpeg', $this->reloadAsset($analysisFailed->getId())->getSource()->getType());
    }

    public function testTheFileTellsItsDetectedTypeAndRefusal(): void
    {
        $workspace = $this->createQuarantineWorkspace();
        $quarantined = $this->createRejectedAsset($workspace, 'image/jpeg', 'image/png');

        $data = $this->request('GET', '/assets/'.$quarantined->getId(), self::OWNER)->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame('image/png', $data['source']['file']['detectedType']);
        $this->assertTrue($data['source']['file']['contentRejected']);
    }

    /**
     * A quarantined asset whose source file was refused by the content check.
     */
    private function createRejectedAsset(Workspace $workspace, string $type, ?string $detectedType, string $ownerId = self::OWNER): Asset
    {
        $file = $this->createFile($workspace, ['type' => $type]);
        $file->setDetectedType($detectedType);
        $file->rejectContent(sprintf('Declared type "%s", content is "%s"', $type, $detectedType));

        $asset = $this->createAsset(['ownerId' => $ownerId, 'no_flush' => true]);
        $asset->setSource($file);
        $asset->setStatus(AssetStatusEnum::Quarantined);
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::SECRET);
        self::getEntityManager()->flush();
        $this->createSourceRendition($asset);

        return $asset;
    }

    private function removeContentCheck(Workspace $workspace): void
    {
        $em = self::getEntityManager();
        $integrations = $em->getRepository(WorkspaceIntegration::class)->findBy(['workspace' => $workspace->getId()]);
        foreach ($integrations as $integration) {
            if (ContentCheckIntegration::NAME === $integration->getIntegration()) {
                foreach ($integrations as $other) {
                    $other->getNeeds()->removeElement($integration);
                }
                $em->remove($integration);
            }
        }
        $em->flush();
    }

    private function findLog(AuditLogActionEnum $action, string $assetId): AuditLog
    {
        $log = self::getEntityManager()->getRepository(AuditLog::class)->findOneBy([
            'action' => $action,
            'objectId' => $assetId,
        ]);
        $this->assertNotNull($log, sprintf('"%s" is logged', $action->getKey()));

        return $log;
    }
}
