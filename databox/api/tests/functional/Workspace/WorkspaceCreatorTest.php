<?php

declare(strict_types=1);

namespace App\Tests\Functional\Workspace;

use Alchemy\RenditionFactory\Config\YamlLoader;
use Alchemy\RenditionFactory\DTO\BuildConfig\Transformation;
use Alchemy\RenditionFactory\DTO\FamilyEnum;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Model\AssetTypeEnum;
use App\Service\Workspace\WorkspaceCreator;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class WorkspaceCreatorTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    public function testDefaultRenditionDefinitions(): void
    {
        [$workspace, $defaults] = $this->createWorkspaceWithDefaults('ws-defaults');
        $definitions = $defaults->renditionDefinitions;

        $this->assertSame(
            ['source', 'main', 'preview', 'thumbnail', 'animatedThumbnail', 'storyContactSheet'],
            array_keys($definitions),
        );
        $this->assertSame(
            ['Source', 'Main', 'Preview', 'Thumbnail', 'AnimatedThumbnail', 'StoryContactSheet'],
            array_values(array_map(fn (RenditionDefinition $d): string => $d->getName(), $definitions)),
        );
        foreach ($definitions as $key => $definition) {
            $this->assertSame($key, $definition->getKey());
        }
        $this->assertCount(6, self::getEntityManager()->getRepository(RenditionDefinition::class)->findBy(['workspace' => $workspace->getId()]));
    }

    public function testSourceIsTheAssetFileAsIs(): void
    {
        [, $defaults] = $this->createWorkspaceWithDefaults('ws-source');
        $source = $defaults->renditionDefinitions['source'];

        $this->assertSame(RenditionDefinition::BUILD_MODE_PICK_SOURCE, $source->getBuildMode());
        $this->assertNull($source->getParent());
        $this->assertSame(AssetTypeEnum::Asset, $source->getTarget());
        $this->assertFalse($source->isSubstitutable());
        $this->assertTrue($source->isDownload());
        $this->assertFalse($source->isBuildFirst());
        $this->assertTrue($source->isUseAsSource());
        $this->assertFalse($source->isUseAsMain());
        $this->assertFalse($source->isUseAsPreview());
        $this->assertFalse($source->isUseAsThumbnail());
        $this->assertFalse($source->isUseAsAnimatedThumbnail());
        $this->assertSame($defaults->renditionPolicy, $source->getPolicy());
    }

    public function testMainIsBuiltForTheWebFromEveryFileFamily(): void
    {
        [, $defaults] = $this->createWorkspaceWithDefaults('ws-main');
        $main = $defaults->renditionDefinitions['main'];

        $this->assertTrue($main->isUseAsMain());
        $this->assertFalse($main->isUseAsSource());
        $this->assertNull($main->getParent());
        $this->assertSame(RenditionDefinition::BUILD_MODE_CUSTOM, $main->getBuildMode());

        $config = new YamlLoader()->parse($main->getDefinition());
        foreach (FamilyEnum::cases() as $family) {
            $this->assertNotNull($config->getFamily($family), sprintf('Main has no build for the "%s" family: its job would be skipped', $family->value));
        }
    }

    public function testPreviewIsBuiltFromMain(): void
    {
        [, $defaults] = $this->createWorkspaceWithDefaults('ws-preview');
        $definitions = $defaults->renditionDefinitions;

        $this->assertSame($definitions['main'], $definitions['preview']->getParent());
        $this->assertSame($definitions['preview'], $definitions['thumbnail']->getParent());
        $this->assertSame($definitions['preview'], $definitions['animatedThumbnail']->getParent());
    }

    public function testAnimationsAreBuiltAsImages(): void
    {
        [, $defaults] = $this->createWorkspaceWithDefaults('ws-animation');

        foreach (['preview', 'thumbnail'] as $key) {
            $config = new YamlLoader()->parse($defaults->renditionDefinitions[$key]->getDefinition());
            $toArray = static fn (FamilyEnum $family): array => array_map(
                static fn (Transformation $transformation): array => $transformation->toArray(),
                $config->getFamily($family)?->getTransformations() ?? [],
            );

            $this->assertNotSame([], $toArray(FamilyEnum::Image), $key);
            $this->assertSame($toArray(FamilyEnum::Image), $toArray(FamilyEnum::Animation), $key);
        }
    }

    public function testIntegrationsProcessingTheSourceNeedTheContentCheck(): void
    {
        [, $defaults] = $this->createWorkspaceWithDefaults('ws-content-check');
        $contentCheck = $defaults->integrations['contentCheck'];

        $this->assertSame(ContentCheckIntegration::NAME, $contentCheck->getIntegration());
        $this->assertFalse($contentCheck->getPublic());
        $this->assertTrue($contentCheck->isEnabled());
        $this->assertSame([], $contentCheck->getConfig(), 'fixMimeType is left disabled');
        $this->assertSame(['contentCheck', 'readMetadata', 'rendition'], array_keys($defaults->integrations));
        foreach (['readMetadata', 'rendition'] as $key) {
            $this->assertContains($contentCheck, $defaults->integrations[$key]->getNeeds(), $key);
        }
    }

    public function testIntegrationsOfAFileAnalysisWorkspaceNeedTheContentCheck(): void
    {
        $workspace = new Workspace();
        $workspace->setName('Analyzed');
        $workspace->setSlug('ws-analyzed');
        $workspace->setOwnerId('custom_owner');
        $workspace->setEnabledLocales(['en']);
        $workspace->setFileAnalysisRequired(true);
        $defaults = self::getService(WorkspaceCreator::class)->createWorkspace($workspace);
        self::getEntityManager()->flush();

        $contentCheck = $defaults->integrations['contentCheck'];
        foreach (['readMetadata', 'rendition', 'fileAnalyzer', 'baseRenditions'] as $key) {
            $this->assertContains($contentCheck, $defaults->integrations[$key]->getNeeds(), $key);
        }
    }

    public function testEveryBuildDefinitionIsValid(): void
    {
        [, $defaults] = $this->createWorkspaceWithDefaults('ws-valid');
        $validator = self::getService(ValidatorInterface::class);

        foreach ($defaults->renditionDefinitions as $key => $definition) {
            $violations = $validator->validateProperty($definition, 'definition');
            $this->assertCount(0, $violations, sprintf('%s: %s', $key, (string) $violations));
        }
    }
}
