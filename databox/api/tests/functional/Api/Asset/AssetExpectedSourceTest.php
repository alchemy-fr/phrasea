<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * "expectedSourceId" refuses to change an asset whose source is no longer the one the client read.
 */
class AssetExpectedSourceTest extends AbstractDataboxTestCase
{
    private const string USER = KeycloakClientTestMock::USER_UID;

    public function testTheSourceIsReplacedWhenItIsTheExpectedOne(): void
    {
        [$asset, $current, $replacement] = $this->createAssetAndReplacement();

        $this->patchAsset($asset, $replacement, $current->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSame($replacement->getId(), $this->reloadSourceId($asset));
    }

    public function testAStaleSourceIsRefused(): void
    {
        [$asset, $current, $replacement] = $this->createAssetAndReplacement();
        $stale = $this->createSourceFile($asset->getWorkspace());
        self::getEntityManager()->flush();

        $this->patchAsset($asset, $replacement, $stale->getId());

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame($current->getId(), $this->reloadSourceId($asset));
    }

    public function testAnAssetWithoutSourceRefusesAnExpectedSource(): void
    {
        [$asset, , $replacement] = $this->createAssetAndReplacement(withSource: false);

        $this->patchAsset($asset, $replacement, $replacement->getId());

        $this->assertResponseStatusCodeSame(409);
        $this->assertNull($this->reloadSourceId($asset));
    }

    /**
     * @return array{Asset, File|null, File}
     */
    private function createAssetAndReplacement(bool $withSource = true): array
    {
        $em = self::getEntityManager();
        $workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => KeycloakClientTestMock::ADMIN_UID]);
        $this->grantUserOnObject(self::USER, $workspace, PermissionInterface::VIEW);

        $asset = $this->createAsset(['ownerId' => self::USER, 'no_flush' => true]);
        $current = null;
        if ($withSource) {
            $current = $this->createSourceFile($workspace);
            $asset->setSource($current);
        }

        // Given to the user as the source of another of their assets, through its source rendition
        $replacement = $this->createSourceFile($workspace);
        $holder = $this->createAsset(['ownerId' => self::USER, 'no_flush' => true]);
        $holder->setSource($replacement);
        $rendition = new AssetRendition();
        $rendition->setAsset($holder);
        $rendition->setDefinition($em->getRepository(RenditionDefinition::class)->findOneBy([
            'workspace' => $workspace,
            'key' => 'source',
        ]));
        $rendition->setFile($replacement);
        $em->persist($rendition);
        $em->flush();

        return [$asset, $current, $replacement];
    }

    private function patchAsset(Asset $asset, File $replacement, string $expectedSourceId): void
    {
        self::getEntityManager()->clear();
        static::createClient()->request('PATCH', '/assets/'.$asset->getId(), [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(self::USER),
                'Content-Type' => 'application/merge-patch+json',
            ],
            'json' => [
                'sourceFileId' => $replacement->getId(),
                'expectedSourceId' => $expectedSourceId,
            ],
        ]);
    }

    private function reloadSourceId(Asset $asset): ?string
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(Asset::class, $asset->getId())?->getSource()?->getId();
    }

    private function createSourceFile(Workspace $workspace): File
    {
        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath('test/'.uniqid().'.jpg');
        $file->setType('image/jpeg');
        self::getEntityManager()->persist($file);

        return $file;
    }
}
