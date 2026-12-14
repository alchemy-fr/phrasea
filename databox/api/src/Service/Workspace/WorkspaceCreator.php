<?php

declare(strict_types=1);

namespace App\Service\Workspace;

use App\Attribute\Type\TextAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\RenditionPolicy;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Integration\Core\FileAnalyzer\FileAnalyzerIntegration;
use App\Integration\Core\ReadMetadata\ReadMetadataIntegration;
use App\Integration\Core\Rendition\RenditionIntegration;
use App\Model\AssetTypeEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Yaml\Yaml;

final readonly class WorkspaceCreator
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function createWorkspace(Workspace $workspace): WorkspaceDefaults
    {
        $renditionPolicy = new RenditionPolicy();
        $renditionPolicy->setWorkspace($workspace);
        $renditionPolicy->setName('Public');
        $renditionPolicy->setPublic(true);
        $renditionPolicy->setEditable(true);
        $this->em->persist($renditionPolicy);

        // The file of the asset as is (Main is the version displayed by the viewer, built for the web)
        $source = new RenditionDefinition();
        $source->setName('Source');
        $source->setKey('source');
        $source->setPolicy($renditionPolicy);
        $source->setWorkspace($workspace);
        $source->setTarget(AssetTypeEnum::Asset);
        $source->setBuildMode(RenditionDefinition::BUILD_MODE_PICK_SOURCE);
        $source->setUseAsSource(true);
        $source->setDownload(true);
        // Replacing the source goes through the asset's own "replace source" action
        $source->setSubstitutable(false);
        $this->em->persist($source);

        $renditionDefs = ['source' => $source];
        foreach ([
            'main' => null,
            'preview' => 'main',
            'thumbnail' => 'preview',
            'animatedThumbnail' => 'preview',
        ] as $renditionName => $parentName) {
            $rendition = new RenditionDefinition();
            $rendition->setParent(null !== $parentName ? $renditionDefs[$parentName] : null);
            $renditionDefs[$renditionName] = $rendition;
            $rendition->setName(ucfirst($renditionName));
            $rendition->setPolicy($renditionPolicy);
            $rendition->setWorkspace($workspace);
            $rendition->setUseAsMain('main' === $renditionName);
            $rendition->setUseAsPreview('preview' === $renditionName);
            $rendition->setUseAsThumbnail('thumbnail' === $renditionName);
            $rendition->setUseAsAnimatedThumbnail('animatedThumbnail' === $renditionName);
            $rendition->setBuildFirst('thumbnail' === $renditionName);
            $buildFile = __DIR__.'/renditions/'.$renditionName.'.yaml';
            if (file_exists($buildFile)) {
                $rendition->setBuildMode(RenditionDefinition::BUILD_MODE_CUSTOM);
                $rendition->setDefinition(file_get_contents($buildFile));
            } else {
                $rendition->setBuildMode(RenditionDefinition::BUILD_MODE_PICK_SOURCE);
            }
            $rendition->setTarget(AssetTypeEnum::Both);
            $rendition->setKey($renditionName);
            $rendition->setSubstitutable(true);
            $this->em->persist($rendition);
        }

        // Thumbnail of the stories without cover, hover image of all stories
        $contactSheet = new RenditionDefinition();
        $contactSheet->setName('StoryContactSheet');
        $contactSheet->setKey('storyContactSheet');
        $contactSheet->setPolicy($renditionPolicy);
        $contactSheet->setWorkspace($workspace);
        $contactSheet->setTarget(AssetTypeEnum::Story);
        $contactSheet->setBuildMode(RenditionDefinition::BUILD_MODE_CUSTOM);
        $contactSheet->setDefinition(file_get_contents(__DIR__.'/renditions/storyContactSheet.yaml'));
        $contactSheet->setUseAsThumbnail(true);
        $contactSheet->setUseAsAnimatedThumbnail(true);
        $contactSheet->setBuildFirst(true);
        $contactSheet->setSubstitutable(true);
        $this->em->persist($contactSheet);
        $renditionDefs['storyContactSheet'] = $contactSheet;

        $attributePolicy = new AttributePolicy();
        $attributePolicy->setWorkspace($workspace);
        $attributePolicy->setPublic(true);
        $attributePolicy->setEditable(true);
        $attributePolicy->setName('Public');
        $this->em->persist($attributePolicy);

        $nameAttribute = new AttributeDefinition();
        $nameAttribute->setWorkspace($workspace);
        $nameAttribute->setPolicy($attributePolicy);
        $nameAttribute->setName('Name');
        $nameAttribute->setSlug('name');
        $nameAttribute->setType(TextAttributeType::NAME);
        $nameAttribute->setTarget(AssetTypeEnum::Both);
        $nameAttribute->setEnabled(true);
        $nameAttribute->setNamePriority(0);
        $nameAttribute->setFillFromName(true);
        $nameAttribute->setPosition(0);
        $nameAttribute->setEditable(true);
        $nameAttribute->setEditableInGui(true);
        $nameAttribute->setMultiple(false);

        // Every integration processing the source file needs it: none runs on a refused file
        $contentCheckIntegration = new WorkspaceIntegration();
        $contentCheckIntegration->setOwnerId($workspace->getOwnerId());
        $contentCheckIntegration->setPublic(false);
        $contentCheckIntegration->setIntegration(ContentCheckIntegration::getName());
        $contentCheckIntegration->setWorkspace($workspace);
        $this->em->persist($contentCheckIntegration);

        $readMetadataIntegration = new WorkspaceIntegration();
        $readMetadataIntegration->setOwnerId($workspace->getOwnerId());
        $readMetadataIntegration->setPublic(false);
        $readMetadataIntegration->setIntegration(ReadMetadataIntegration::getName());
        $readMetadataIntegration->setWorkspace($workspace);
        $readMetadataIntegration->getNeeds()->add($contentCheckIntegration);
        $this->em->persist($readMetadataIntegration);

        $renditionIntegration = new WorkspaceIntegration();
        $renditionIntegration->setOwnerId($workspace->getOwnerId());
        $renditionIntegration->setPublic(true);
        $renditionIntegration->setWorkspace($workspace);
        $renditionIntegration->setIntegration(RenditionIntegration::getName());
        $renditionIntegration->getNeeds()->add($contentCheckIntegration);

        $integrations = [
            'contentCheck' => $contentCheckIntegration,
            'readMetadata' => $readMetadataIntegration,
            'rendition' => $renditionIntegration,
        ];

        if ($workspace->isFileAnalysisRequired()) {
            $fileAnalyzerIntegration = new WorkspaceIntegration();
            $fileAnalyzerIntegration->setOwnerId($workspace->getOwnerId());
            $fileAnalyzerIntegration->setPublic(false);
            $fileAnalyzerIntegration->setIntegration(FileAnalyzerIntegration::getName());
            $fileAnalyzerIntegration->setWorkspace($workspace);
            $fileAnalyzerIntegration->setConfig(Yaml::parse(file_get_contents(__DIR__.'/fileAnalyzers.yaml')));
            $fileAnalyzerIntegration->getNeeds()->add($contentCheckIntegration);
            $fileAnalyzerIntegration->getNeeds()->add($readMetadataIntegration);
            $this->em->persist($fileAnalyzerIntegration);

            $renditionBaseIntegration = new WorkspaceIntegration();
            $renditionBaseIntegration->setName('Base Renditions');
            $renditionBaseIntegration->setConfig(['renditions' => [$renditionDefs['thumbnail']->getId()]]);
            $renditionBaseIntegration->setOwnerId($workspace->getOwnerId());
            $renditionBaseIntegration->setPublic(true);
            $renditionBaseIntegration->setWorkspace($workspace);
            $renditionBaseIntegration->setIntegration(RenditionIntegration::getName());
            $renditionBaseIntegration->getNeeds()->add($contentCheckIntegration);
            $this->em->persist($renditionBaseIntegration);

            $renditionIntegration->getNeeds()->add($fileAnalyzerIntegration);
            $renditionIntegration->getNeeds()->add($renditionBaseIntegration);

            $integrations['fileAnalyzer'] = $fileAnalyzerIntegration;
            $integrations['baseRenditions'] = $renditionBaseIntegration;
        }

        $this->em->persist($renditionIntegration);

        $this->em->persist($nameAttribute);
        $this->em->persist($workspace);

        return new WorkspaceDefaults(
            $renditionPolicy,
            $renditionDefs,
            $attributePolicy,
            $nameAttribute,
            $integrations,
        );
    }
}
