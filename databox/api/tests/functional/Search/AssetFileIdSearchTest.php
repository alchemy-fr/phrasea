<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Entity\Core\Asset;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\File;
use App\Tests\Functional\AbstractSearchTestCase;
use App\Tests\Functional\Api\Asset\AssetApiTestTrait;

/**
 * "@fileId" matches the assets whose current source or a previous source version is the file;
 * a bare UUID in the full-text query matches the asset having this ID or using this file.
 */
class AssetFileIdSearchTest extends AbstractSearchTestCase
{
    use AssetApiTestTrait;

    private const string UNKNOWN_ID = '7b2d1d6e-0f9a-4b1c-9c41-1f0d6d0c2f11';

    private static function releaseIndex(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
    }

    public function testSearchByFileId(): void
    {
        // The searching user must not own the workspace: its owner reads every asset in it
        $workspace = $this->createWorkspace([
            'public' => true,
            'ownerId' => 'workspace_owner',
        ]);
        $oldSource = $this->createFile($workspace);
        $newSource = $this->createFile($workspace);
        $otherSource = $this->createFile($workspace);
        $privateSource = $this->createFile($workspace);

        $holder = $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Holder',
            'public' => true,
            'ownerId' => self::OWNER,
            'no_flush' => true,
        ]);
        $holder->setSource($oldSource);
        $other = $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Other',
            'public' => true,
            'no_flush' => true,
        ]);
        $other->setSource($otherSource);
        $private = $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Private',
            'ownerId' => 'another_owner',
            'no_flush' => true,
        ]);
        $private->setSource($privateSource);
        $em = self::getEntityManager();
        $em->flush();

        // The replaced source is kept as a version
        $holder->setSource($newSource);
        $em->flush();

        self::releaseIndex();

        $oldId = $oldSource->getId();
        $newId = $newSource->getId();
        $otherId = $otherSource->getId();

        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', $newId)]], ['Holder']);
        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', $oldId)]], ['Holder']);
        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', $otherId)]], ['Other']);
        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', self::UNKNOWN_ID)]], []);
        $this->assertSearch(['conditions' => [sprintf('@fileId IN ("%s", "%s")', $oldId, $otherId)]], ['Holder', 'Other']);
        $this->assertSearch(['conditions' => [sprintf('NOT (@fileId = "%s")', $oldId)]], ['Other']);

        // Only the assets the user can read
        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', $privateSource->getId())]], []);

        // Full-text: a bare UUID is also an asset ID or a file ID
        $this->assertSearch(['query' => $newId], ['Holder']);
        $this->assertSearch(['query' => strtoupper($oldId)], ['Holder']);
        $this->assertSearch(['query' => ' '.$other->getId().' '], ['Other']);
        $this->assertSearch(['query' => self::UNKNOWN_ID], []);
        $this->assertSearch(['query' => $private->getId()], []);

        $version = $this->findVersion($holder->getId(), $oldId);
        $this->request('DELETE', '/asset-file-versions/'.$version->getId(), self::OWNER);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('asset');

        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', $oldId)]], []);
        $this->assertSearch(['query' => $oldId], []);
        $this->assertSearch(['conditions' => [sprintf('@fileId = "%s"', $newId)]], ['Holder']);
    }

    private function findVersion(string $assetId, string $fileId): AssetFileVersion
    {
        $em = self::getEntityManager();
        $em->clear();

        $version = $em->getRepository(AssetFileVersion::class)->findOneBy([
            'asset' => $em->getReference(Asset::class, $assetId),
            'file' => $em->getReference(File::class, $fileId),
        ]);
        self::assertInstanceOf(AssetFileVersion::class, $version);

        return $version;
    }

    /**
     * @param array<string, mixed> $query
     * @param string[]             $expectedNames
     */
    private function assertSearch(array $query, array $expectedNames): void
    {
        $response = $this->request('GET', '/assets', self::OWNER, null, [
            'query' => $query,
        ]);

        $data = $this->getDataFromResponse($response, 200)['member'];
        $names = array_map(fn (array $asset): ?string => $asset['name'] ?? null, $data);
        sort($names);

        self::assertSame($expectedNames, $names, sprintf('Unexpected results for %s', json_encode($query)));
    }
}
