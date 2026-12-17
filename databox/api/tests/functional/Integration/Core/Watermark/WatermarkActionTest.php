<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Core\Watermark;

use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Watermark\WatermarkAction;
use App\Integration\Core\Watermark\WatermarkIntegration;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use Symfony\Component\Console\Output\NullOutput;

final class WatermarkActionTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string FIXTURE_IMAGE = __DIR__.'/../../../../fixtures/files/alchemy.png';

    public function testTheRenditionIsReplacedByAWatermarkedImageOfTheSameFormat(): void
    {
        $em = self::getEntityManager();
        [$workspace] = $this->createWorkspaceWithDefaults('watermark');
        $definition = $this->createRenditionDefinition($workspace, $this->createRenditionPolicy($workspace, 'low'), 'Low res');
        $attribute = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'policy' => $this->createAttributePolicy(['workspace' => $workspace, 'name' => 'watermark']),
            'name' => 'Credit',
            'slug' => 'credit',
        ]);

        $path = sprintf('test/%s.png', uniqid());
        $storage = self::getService(FileStorageManager::class);
        $original = (string) file_get_contents(self::FIXTURE_IMAGE);
        $storage->store($path, $original);
        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath($path);
        $file->setType('image/png');
        $file->setOriginalName('alchemy.png');
        $file->setExtension('png');
        $file->setSize(strlen($original));
        $em->persist($file);

        $asset = $this->createAsset([
            'workspace' => $workspace,
            'attributes' => [['definition' => $attribute, 'value' => 'Alchemy']],
        ]);
        $asset->setSource($file);
        $rendition = $this->createAssetRendition($asset, $definition, $file);

        $integration = new WorkspaceIntegration();
        $integration->setWorkspace($workspace);
        $integration->setOwnerId($workspace->getOwnerId());
        $integration->setPublic(false);
        $integration->setIntegration(WatermarkIntegration::getName());
        $integration->setConfig([
            'attributeName' => 'credit',
            'applyToRenditions' => [$definition->getId()],
        ]);
        $em->persist($integration);
        $em->flush();

        self::getService(WatermarkAction::class)->handle(new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            new Inputs([
                'assetId' => $asset->getId(),
                'integrationId' => $integration->getId(),
            ]),
            new EnvContainer(),
            new Outputs(),
        ));

        $em->clear();
        $watermarked = $em->find(AssetRendition::class, $rendition->getId())->getFile();
        $this->assertNotSame($file->getId(), $watermarked->getId());
        $this->assertSame('image/png', $watermarked->getType());

        $stream = $storage->getStream($watermarked->getPath());
        $content = (string) stream_get_contents($stream);
        fclose($stream);
        $this->assertNotSame($original, $content);
        $size = getimagesizefromstring($content);
        $originalSize = getimagesizefromstring($original);
        $this->assertIsArray($size);
        $this->assertSame('image/png', $size['mime']);
        $this->assertSame([$originalSize[0], $originalSize[1]], [$size[0], $size[1]]);
    }
}
