<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Rendition;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\MessengerBundle\Transport\TestTransport;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Asset\AssetApiTestTrait;

/**
 * POST /renditions with a "buildDefinition": the definition is written by the user, who may have
 * it output its input as it is. Built from the source file, it is thus only created by whoever
 * gets the content of that file (see FileVoter::READ_CONTENT), the editors of the asset included.
 */
final class DynamicRenditionSourceAccessTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use RenditionTestTrait;

    private const string BUILD_DEFINITION = <<<'YAML'
image:
    transformations:
        -
            module: imagine
            options:
                filters:
                    grayscale: ~
YAML;

    public function testADynamicRenditionIsBuiltFromTheSourceByWhoGetsItsContent(): void
    {
        $workspace = $this->createOwnedWorkspace('custom_owner');
        $this->addUserOnWorkspace(self::OWNER, $workspace->getId());

        $source = $this->createFile($workspace);
        $asset = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setSource($source);
        self::getEntityManager()->flush();

        $private = $this->createRenditionPolicy($workspace, 'Private', public: false);
        $this->createAssetRendition($asset, $this->createRenditionDefinition($workspace, $private, 'original', ['useAsSource' => true]), $source);
        $public = $this->createRenditionPolicy($workspace, 'Open');
        $preview = $this->createAssetRendition($asset, $this->createRenditionDefinition($workspace, $public, 'preview'), $this->createFile($workspace));

        $create = function (string $name, ?string $sourceRenditionId = null) use ($asset): void {
            self::getEntityManager()->clear();
            $client = static::createClient();
            // The build itself is left out: it would fetch the file
            $transport = self::getContainer()->get('messenger.transport.heavy');
            \assert($transport instanceof TestTransport);
            $transport->intercept();

            $client->request('POST', '/renditions', [
                'headers' => self::authHeaders(self::OWNER),
                'json' => array_filter([
                    'assetId' => $asset->getId(),
                    'name' => $name,
                    'buildDefinition' => self::BUILD_DEFINITION,
                    'sourceRenditionId' => $sourceRenditionId,
                ]),
            ]);
        };

        $create('from-source');
        $this->assertResponseStatusCodeSame(403);

        // A rendition the user reads is theirs to build from
        $create('from-preview', $preview->getId());
        $this->assertResponseStatusCodeSame(201);

        $this->grantUserOnObject(self::OWNER, $private, PermissionInterface::CHILD_VIEW);
        $create('from-source');
        $this->assertResponseStatusCodeSame(201);
    }
}
