<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Asset;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\FilesystemUtils;
use Alchemy\CoreBundle\Util\StringUtil;
use Alchemy\CoreBundle\Util\ZipUtil;
use Alchemy\MetadataManipulatorBundle\MetadataManipulator;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\StorageBundle\Storage\PathGeneratorInterface;
use Alchemy\StorageBundle\Util\FileUtil;
use App\Automation\Export\ExportPathTemplate;
use App\Automation\Export\ExportPathVariables;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\AssetExport;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Integration\PusherTrait;
use App\Model\ExportStatusEnum;
use App\Model\MediaClip;
use App\Model\UserData;
use App\Repository\Core\AssetRenditionRepository;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Attribute\AttributeMetadataEmbedder;
use App\Service\Asset\FileFetcher;
use App\Service\Clip\ClipException;
use App\Service\Clip\ClipResolver;
use App\Service\Clip\MediaClipper;
use App\Service\Export\ArchivePathRegistry;
use App\Service\Metadata\FileMetadataEmbedder;
use App\Service\Metadata\RenditionDefinitionMetadataEmbedder;
use App\Service\Storage\TemporaryFiles;
use App\Service\Workspace\TermsManager;
use App\Service\Workspace\TermsPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use PHPExiftool\Driver\Metadata\MetadataBag;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class AssetExportProcessHandler
{
    use PusherTrait;
    use SecurityAwareTrait;

    /**
     * Items in a batch, per file downloaded at once.
     */
    private const int BATCH_SIZE_FACTOR = 4;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ExportPathVariables $pathVariables,
        private readonly FileFetcher $fileFetcher,
        private readonly MetadataManipulator $metadataManipulator,
        private readonly RenditionDefinitionMetadataEmbedder $definitionMetadataEmbedder,
        private readonly FileMetadataEmbedder $fileMetadataEmbedder,
        private readonly FileStorageManager $fileStorageManager,
        private readonly PathGeneratorInterface $pathGenerator,
        private readonly AttributeMetadataEmbedder $attributeMetadataEmbedder,
        private readonly TermsManager $termsManager,
        private readonly TermsPdfGenerator $termsPdfGenerator,
        private readonly LoggerInterface $logger,
        private readonly MediaClipper $mediaClipper,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
        private readonly TemporaryFiles $temporaryFiles,
        #[Autowire(env: 'int:EXPORT_DOWNLOAD_CONCURRENCY')]
        private readonly int $downloadConcurrency,
    ) {
    }

    public function __invoke(AssetExportProcess $message): void
    {
        /** @var AssetExport $export */
        $export = DoctrineUtil::findStrict($this->em, AssetExport::class, $message->id);
        $export->setStatus(ExportStatusEnum::InProgress);
        $this->em->persist($export);
        $this->em->flush();

        $this->triggerExportPush($export->getId(), 'progress', [
            'progress' => 0,
        ]);

        try {
            $renditionIds = $export->getRenditions();
            $userData = $export->getUserData();
            $user = self::createUserFromData($userData);

            // Scalars only: the entity manager is cleared after each batch
            $items = $this->getExportItems($export);
            $total = count($items) + 2;
            $i = 0;
            $fileCount = 0;

            $archiveDir = $this->temporaryFiles->createPath('archive-dir');
            mkdir($archiveDir, 0755, true);
            $archiveSrc = null;

            // Hardcoded metadata depends only on the rendition definition: resolve lazily, once per definition.
            $definitionMetadataCache = [];
            $workspaceIds = [];
            $attachmentsExported = [];

            // Every entry of the archive goes through it, so that none overwrites another
            $registry = new ArchivePathRegistry();
            $exportTemplate = $export->getFileNameTemplate();
            /** @var array<string, string> $workspaceTemplates indexed by workspace ID */
            $workspaceTemplates = [];
            /** @var array<string, true> $exportedRenditions indexed by item and rendition */
            $exportedRenditions = [];

            try {
                // The files of a batch are downloaded at once, then processed one by one, in the order of the items
                foreach (array_chunk($items, max(1, $this->downloadConcurrency) * self::BATCH_SIZE_FACTOR) as $batch) {
                    // The attribute filter rules of the assets of the batch, evaluated at once
                    $this->attributeFilterChecker->preload(
                        $this->getAssetRepository()->findByIds(array_values(array_unique(array_column($batch, 'assetId')))),
                        $userData->id,
                        $userData->groupsId,
                    );
                    /** @var array<string, File> $toDownload */
                    $toDownload = [];
                    $batchTasks = [];
                    foreach ($batch as $item) {
                        $attachmentTasks = [];
                        if (!isset($attachmentsExported[$item['assetId']])) {
                            $attachmentsExported[$item['assetId']] = true;
                            $attachmentTasks = $this->prepareAttachments($item['assetId'], $userData, $archiveDir, $registry, $toDownload);
                        }

                        $batchTasks[] = [
                            'renditions' => $this->prepareRenditions($item, $renditionIds, $userData, $archiveDir, $registry, $exportTemplate, $workspaceTemplates, $exportedRenditions, $toDownload),
                            'attachments' => $attachmentTasks,
                        ];
                    }

                    $failures = $this->fileFetcher->getFiles($toDownload, $this->downloadConcurrency);

                    foreach ($batch as $k => $item) {
                        $clip = MediaClip::fromArray($item['clip']);

                        // The attribute values depend on the rendition definition, and the source
                        // overrides on the exported file: cache both by what they depend on.
                        $sourceMetadataCache = [];
                        $attributeMetadataCache = [];

                        foreach ($batchTasks[$k]['renditions'] as $task) {
                            if (isset($failures[$task['path']])) {
                                throw $failures[$task['path']];
                            }

                            if ($this->exportRendition($task, $item, $clip, $user, $archiveDir, $registry, $sourceMetadataCache, $attributeMetadataCache, $definitionMetadataCache)) {
                                ++$fileCount;
                                $workspaceIds[$task['rendition']->getAsset()->getWorkspaceId()] = true;
                            }
                        }

                        foreach ($batchTasks[$k]['attachments'] as $task) {
                            if (isset($failures[$task['path']])) {
                                $this->logger->error('Failed to fetch attachment file for export', [
                                    'exception' => $failures[$task['path']],
                                    'assetId' => $item['assetId'],
                                    'attachmentId' => $task['attachmentId'],
                                ]);

                                continue;
                            }

                            ++$fileCount;
                        }

                        $this->triggerExportPush($export->getId(), 'progress', [
                            'progress' => ++$i / $total,
                        ]);
                    }

                    // The entities of a batch are used from its preparation to its processing
                    $this->em->clear();
                }

                $export = $this->refresh($export);

                if (0 === $fileCount) {
                    $export->setStatus(ExportStatusEnum::Failed);
                    $this->em->persist($export);
                    $this->em->flush();

                    $this->triggerExportPush($export->getId(), 'error', [
                        'error' => 'No files to export (insufficient permissions).',
                    ]);

                    return;
                }

                $this->exportTermsPdf(array_keys($workspaceIds), $archiveDir, $registry);

                $archivePath = $this->pathGenerator->generatePath('zip', 'exports/');
                $archiveSrc = $this->temporaryFiles->createPath('archive-file', 'zip');

                ZipUtil::zipDirectory($archiveDir, $archiveSrc, 'content');
                $this->triggerExportPush($export->getId(), 'progress', [
                    'progress' => ++$i / $total,
                ]);

                $fd = fopen($archiveSrc, 'r');
                if (false === $fd) {
                    throw new \RuntimeException(sprintf('Unable to open file %s', $archiveSrc));
                }
                $this->fileStorageManager->storeStream($archivePath, $fd);
                fclose($fd);
                $export->setPath($archivePath);

                $this->triggerExportPush($export->getId(), 'progress', [
                    'progress' => ++$i / $total,
                ]);

                $export->setStatus(ExportStatusEnum::Ready);
                $this->em->persist($export);
                $this->em->flush();

                // The signed URL is only served by GET /asset-exports/{id}, to the export owner
                $this->triggerExportPush($export->getId(), 'ready', []);
            } finally {
                FilesystemUtils::rrmdir($archiveDir);
                if (null !== $archiveSrc && is_file($archiveSrc)) {
                    unlink($archiveSrc);
                }
            }
        } catch (\Throwable $e) {
            $export = $this->refresh($export);
            $export->setStatus(ExportStatusEnum::Failed);
            $this->em->persist($export);
            $this->em->flush();

            $this->triggerExportPush($export->getId(), 'error', [
                'error' => 'Unexpected error while preparing export.',
            ]);
        }
    }

    /**
     * The clip of a basket item replaces the region of interest of its asset.
     *
     * @return list<array{assetId: string, basketAssetId: string|null, clip: array<string, mixed>|null}>
     */
    private function getExportItems(AssetExport $export): array
    {
        $ignoreRoi = $export->isIgnoreRoi();
        $basketAssetIds = $export->getBasketAssets();
        if (null === $basketAssetIds) {
            $assetIds = $export->getAssets();

            /** @var array<string, Asset> $assets */
            $assets = [];
            if (!$ignoreRoi) {
                foreach ($this->em->getRepository(Asset::class)->findBy(['id' => $assetIds]) as $asset) {
                    $assets[$asset->getId()] = $asset;
                }
            }

            return array_map(static fn (string $assetId): array => [
                'assetId' => $assetId,
                'basketAssetId' => null,
                'clip' => isset($assets[$assetId]) ? ClipResolver::forAsset($assets[$assetId], $ignoreRoi)?->toArray() : null,
            ], $assetIds);
        }

        /** @var array<string, BasketAsset> $basketAssets */
        $basketAssets = [];
        foreach ($this->em->getRepository(BasketAsset::class)->findBy(['id' => $basketAssetIds]) as $basketAsset) {
            $basketAssets[$basketAsset->getId()] = $basketAsset;
        }

        $items = [];
        foreach ($basketAssetIds as $basketAssetId) {
            // Removed from its basket since the export was requested
            if (null === $basketAsset = $basketAssets[$basketAssetId] ?? null) {
                continue;
            }

            $items[] = [
                'assetId' => $basketAsset->getAsset()->getId(),
                'basketAssetId' => $basketAsset->getId(),
                'clip' => ClipResolver::forBasketAsset($basketAsset, $ignoreRoi)?->toArray(),
            ];
        }

        return $items;
    }

    /**
     * The renditions of the item the user may read (rendition policies, and the asset policies that
     * apply to that user, see AssetRenditionVoter), scheduled for download into $toDownload.
     *
     * @param array{assetId: string, basketAssetId: string|null, clip: array<string, mixed>|null} $item
     * @param string[]                                                                            $renditionIds
     * @param array<string, string>                                                               $workspaceTemplates
     * @param array<string, true>                                                                 $exportedRenditions
     * @param array<string, File>                                                                 $toDownload
     *
     * @return list<array{rendition: AssetRendition, path: string, relativePath: string, relativePrefix: string, ext: string}>
     */
    private function prepareRenditions(
        array $item,
        array $renditionIds,
        UserData $userData,
        string $archiveDir,
        ArchivePathRegistry $registry,
        ?string $exportTemplate,
        array &$workspaceTemplates,
        array &$exportedRenditions,
        array &$toDownload,
    ): array {
        $renditions = $this->getAssetRenditionRepository()->findAssetRenditions($item['assetId'], [
            AssetRenditionRepository::OPT_DEFINITION_IDS => $renditionIds,
            AssetRenditionRepository::OPT_WITH_FILE => true,
        ]);

        $template = null;
        $assetVariables = null;
        $tasks = [];
        foreach ($renditions as $rendition) {
            if (!$this->isGrantedForUser($userData, AbstractVoter::READ, $rendition)) {
                continue;
            }

            // The same asset listed twice: its file, processed in place, is exported once.
            // The same asset from two basket items is exported twice (their clips may differ).
            $key = ($item['basketAssetId'] ?? $item['assetId']).'|'.$rendition->getId();
            if (isset($exportedRenditions[$key])) {
                continue;
            }

            /** @var File $file loaded with OPT_WITH_FILE */
            $file = $rendition->getFile();
            $asset = $rendition->getAsset();
            $template ??= $this->getFileNameTemplate($asset, $exportTemplate, $workspaceTemplates);
            $assetVariables ??= $this->pathVariables->getAssetVariables($asset, $template);
            $fileVariables = $this->pathVariables->getFileVariables($file, $rendition->getName(), $asset);

            try {
                try {
                    $relativePath = ExportPathTemplate::render($template, $assetVariables + $fileVariables);
                } catch (\InvalidArgumentException $e) {
                    $this->logger->warning('The export file name template does not apply to the file: the default one is used', [
                        'exception' => $e,
                        'assetId' => $item['assetId'],
                        'rendition' => $rendition->getName(),
                        'template' => $template,
                    ]);
                    $relativePath = ExportPathTemplate::render(
                        ExportPathTemplate::ARCHIVE_DEFAULT,
                        $this->pathVariables->getAssetVariables($asset, ExportPathTemplate::ARCHIVE_DEFAULT) + $fileVariables,
                    );
                }

                [$relativePath, $path] = $this->reservePath($registry, $archiveDir, $relativePath);
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                $this->logger->error('Invalid path of an exported file: it is not exported', [
                    'exception' => $e,
                    'assetId' => $item['assetId'],
                    'rendition' => $rendition->getName(),
                ]);

                continue;
            }

            // The extension kept by the registry, replaced when clipping changes the format
            $extension = $fileVariables['ext'];
            $ext = null !== $extension && '' !== $extension ? '.'.$extension : '';
            $ext = '' !== $ext && 0 === strcasecmp(substr($relativePath, -strlen($ext)), $ext)
                ? substr($relativePath, -strlen($ext))
                : '';

            $exportedRenditions[$key] = true;
            $toDownload[$path] = $file;
            $tasks[] = [
                'rendition' => $rendition,
                'path' => $path,
                'relativePath' => $relativePath,
                'relativePrefix' => substr($relativePath, 0, strlen($relativePath) - strlen($ext)),
                'ext' => $ext,
            ];
        }

        return $tasks;
    }

    /**
     * The template of the export, or else of the workspace of the asset, or else the default one.
     *
     * @param array<string, string> $workspaceTemplates
     */
    private function getFileNameTemplate(Asset $asset, ?string $exportTemplate, array &$workspaceTemplates): string
    {
        if (null !== $exportTemplate) {
            return $exportTemplate;
        }

        $workspaceId = $asset->getWorkspaceId();
        if (!isset($workspaceTemplates[$workspaceId])) {
            $template = $asset->getWorkspace()?->getExportFileNameTemplate();
            if (null !== $template && null !== $error = ExportPathTemplate::validateArchive($template)) {
                $this->logger->warning('Invalid export file name template of the workspace: the default one is used', [
                    'workspaceId' => $workspaceId,
                    'error' => $error,
                ]);
                $template = null;
            }

            $workspaceTemplates[$workspaceId] = $template ?? ExportPathTemplate::ARCHIVE_DEFAULT;
        }

        return $workspaceTemplates[$workspaceId];
    }

    /**
     * Reserves the path of an entry, then creates its directory. Nothing is written out of the
     * archive directory: the path is checked before the directory is created, then once resolved.
     *
     * @return array{string, string} the relative path reserved, and the absolute one
     *
     * @throws \InvalidArgumentException|\RuntimeException when the path cannot be used
     */
    private function reservePath(ArchivePathRegistry $registry, string $archiveDir, string $relativePath): array
    {
        $relativePath = $registry->reserve($relativePath);
        $path = $archiveDir.'/'.$relativePath;

        try {
            if (str_starts_with($relativePath, '/') || in_array('..', explode('/', $relativePath), true)) {
                throw new \InvalidArgumentException(sprintf('The export entry "%s" is out of the archive', $relativePath));
            }

            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException(sprintf('Unable to create the directory of the export entry "%s"', $relativePath));
            }

            $root = realpath($archiveDir);
            $realDir = realpath($dir);
            if (false === $root || false === $realDir || !str_starts_with($realDir.'/'.basename($path), $root.'/')) {
                throw new \InvalidArgumentException(sprintf('The export entry "%s" is out of the archive', $relativePath));
            }
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $registry->release($relativePath);

            throw $e;
        }

        return [$relativePath, $path];
    }

    /**
     * Clips the downloaded rendition file, then writes its metadata.
     *
     * @param array{rendition: AssetRendition, path: string, relativePath: string, relativePrefix: string, ext: string} $task
     * @param array{assetId: string, basketAssetId: string|null, clip: array<string, mixed>|null}                       $item
     * @param array<string, MetadataBag|null>                                                                           $sourceMetadataCache
     * @param array<string, MetadataBag|null>                                                                           $attributeMetadataCache
     * @param array<string, MetadataBag|null>                                                                           $definitionMetadataCache
     *
     * @return bool whether the file is exported
     */
    private function exportRendition(
        array $task,
        array $item,
        ?MediaClip $clip,
        JwtUser $user,
        string $archiveDir,
        ArchivePathRegistry $registry,
        array &$sourceMetadataCache,
        array &$attributeMetadataCache,
        array &$definitionMetadataCache,
    ): bool {
        $rendition = $task['rendition'];
        $asset = $rendition->getAsset();
        $file = $rendition->getFile();
        $renditionName = $rendition->getName();
        $path = $task['path'];

        if (null !== $clip) {
            try {
                $clipped = $this->mediaClipper->apply($path, $file->getType(), $clip);
                if ($clipped->transformed) {
                    unlink($path);
                    if (null !== $clipped->extension && '.'.$clipped->extension !== $task['ext']) {
                        $registry->release($task['relativePath']);
                        try {
                            [, $path] = $this->reservePath($registry, $archiveDir, $task['relativePrefix'].'.'.$clipped->extension);
                        } catch (\InvalidArgumentException|\RuntimeException $e) {
                            $this->logger->error('Invalid path of a clipped exported file: it is not exported', [
                                'exception' => $e,
                                'assetId' => $item['assetId'],
                                'basketAssetId' => $item['basketAssetId'],
                                'rendition' => $renditionName,
                            ]);

                            return false;
                        }
                    }
                    rename($clipped->path, $path);
                }
            } catch (ClipException $e) {
                // Never export the whole file in place of the clipped one
                $this->logger->error('Failed to clip the exported file: it is not exported', [
                    'exception' => $e,
                    'assetId' => $item['assetId'],
                    'basketAssetId' => $item['basketAssetId'],
                    'rendition' => $renditionName,
                ]);
                @unlink($path);
                $registry->release($task['relativePath']);

                return false;
            } finally {
                $this->mediaClipper->cleanUp();
            }
        }

        $definition = $rendition->getDefinition();

        if ($definition?->isWriteMetadata()) {
            $bag = new MetadataBag();

            // the metadata the application overrode on the source file, and only
            // when that very file is the one being exported
            if (!array_key_exists($file->getId(), $sourceMetadataCache)) {
                $sourceMetadataCache[$file->getId()] = $this->fileMetadataEmbedder->buildExportedFileMetadataBag($asset, $file);
            }
            $sourceMetadata = $sourceMetadataCache[$file->getId()];

            if ($sourceMetadata instanceof MetadataBag) {
                foreach ($sourceMetadata as $meta) {
                    $bag->set($meta->getTagGroup()->getId(), $meta);
                }
            }

            if (!array_key_exists($definition->getId(), $attributeMetadataCache)) {
                $attributeMetadataCache[$definition->getId()] = $this->attributeMetadataEmbedder->buildMetadataBag($asset, $definition, $user);
            }
            $attributeMetadata = $attributeMetadataCache[$definition->getId()];

            if ($attributeMetadata instanceof MetadataBag) {
                foreach ($attributeMetadata as $meta) {
                    $bag->set($meta->getTagGroup()->getId(), $meta);
                }
            }

            if (!array_key_exists($definition->getId(), $definitionMetadataCache)) {
                $definitionMetadataCache[$definition->getId()] = $this->definitionMetadataEmbedder->buildMetadataBag($definition);
            }
            $definitionMetadata = $definitionMetadataCache[$definition->getId()];
            if (null !== $definitionMetadata) {
                foreach ($definitionMetadata as $meta) {
                    $bag->set($meta->getTagGroup()->getId(), $meta);
                }
            }

            if ($bag->count() > 0) {
                $tmpFile = null;
                try {
                    $writer = $this->metadataManipulator->createWriter();
                    $writer->disableConversion();

                    $tmpFile = $this->temporaryFiles->createPath('metadata-file');
                    $writer->write($path, $bag, destination: $tmpFile);
                    unlink($path);
                    rename($tmpFile, $path);
                } catch (\Throwable $e) {
                    if (null !== $tmpFile && is_file($tmpFile)) {
                        @unlink($tmpFile);
                    }
                    // The rendition file format may not support metadata writing; skip embedding for this file.
                    $this->logger->error('Failed to write metadata into exported file', [
                        'exception' => $e,
                        'assetId' => $item['assetId'],
                        'rendition' => $renditionName,
                    ]);
                }
            }
        }

        return true;
    }

    /**
     * The attachments of the asset the user may read, each through the file of its exported
     * rendition (see getAttachmentFile()), scheduled for download into $toDownload.
     *
     * @param array<string, File> $toDownload
     *
     * @return list<array{attachmentId: string, path: string}>
     */
    private function prepareAttachments(string $assetId, UserData $userData, string $archiveDir, ArchivePathRegistry $registry, array &$toDownload): array
    {
        $tasks = [];

        $asset = $this->em->find(Asset::class, $assetId);
        if (!$asset instanceof Asset || !$this->isGrantedForUser($userData, AbstractVoter::READ, $asset)) {
            return $tasks;
        }

        /** @var AssetAttachment[] $attachments */
        $attachments = $this->em->getRepository(AssetAttachment::class)->findBy([
            'asset' => $assetId,
        ], [
            'priority' => 'DESC',
        ]);

        foreach ($attachments as $attachment) {
            $attachedAsset = $attachment->getAttachment();
            if (null === $attachedAsset || !$this->isGrantedForUser($userData, AbstractVoter::READ, $attachedAsset)) {
                continue;
            }

            $file = $this->getAttachmentFile($attachedAsset, $userData);
            if (null === $file) {
                continue;
            }

            $extension = FileUtil::getExtensionFromType($file->getType());
            $ext = $extension ? '.'.$extension : '';

            $name = $attachment->getName() ?: pathinfo($file->getFileName(), PATHINFO_FILENAME);

            try {
                [, $path] = $this->reservePath($registry, $archiveDir, sprintf('attachments/%s-%s%s', StringUtil::slugify($name), $attachment->getId(), $ext));
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                $this->logger->error('Invalid path of an exported attachment: it is not exported', [
                    'exception' => $e,
                    'assetId' => $assetId,
                    'attachmentId' => $attachment->getId(),
                ]);

                continue;
            }

            $toDownload[$path] = $file;
            $tasks[] = [
                'attachmentId' => $attachment->getId(),
                'path' => $path,
            ];
        }

        return $tasks;
    }

    /**
     * The file of the first public rendition used as main of the attached asset, or else of its
     * first public one picking the source file, the user may read (asset policies apply). The
     * source of an asset is only delivered to its owner (see AssetOutputMapper): an attachment
     * goes through a rendition, whatever the user.
     */
    private function getAttachmentFile(Asset $attachedAsset, UserData $userData): ?File
    {
        /** @var AssetRendition[] $renditions ordered by priority */
        $renditions = $this->getAssetRenditionRepository()->findAssetRenditions($attachedAsset->getId(), [
            AssetRenditionRepository::OPT_WITH_FILE => true,
        ]);
        $renditions = array_filter(
            $renditions,
            fn (AssetRendition $rendition): bool => (bool) $rendition->getDefinition()?->getPolicy()?->isPublic()
                && $this->isGrantedForUser($userData, AbstractVoter::READ, $rendition),
        );

        foreach ([
            static fn (RenditionDefinition $definition): bool => $definition->isUseAsMain(),
            static fn (RenditionDefinition $definition): bool => RenditionDefinition::BUILD_MODE_PICK_SOURCE === $definition->getBuildMode(),
        ] as $matches) {
            foreach ($renditions as $rendition) {
                if ($matches($rendition->getDefinition())) {
                    return $rendition->getFile();
                }
            }
        }

        return null;
    }

    /**
     * @param string[] $workspaceIds
     */
    private function exportTermsPdf(array $workspaceIds, string $archiveDir, ArchivePathRegistry $registry): void
    {
        foreach (DoctrineUtil::getFromIds($this->em->getRepository(Workspace::class), $workspaceIds) as $workspace) {
            $workspaceId = $workspace->getId();
            if (!$workspace->isAttachTermsToExports()) {
                continue;
            }

            $terms = $this->termsManager->getCurrentTerms($workspace);
            if (null === $terms) {
                continue;
            }

            try {
                $pdf = $this->termsManager->getPdfContent($terms) ?? $this->termsPdfGenerator->generatePdf($terms);
                [, $path] = $this->reservePath($registry, $archiveDir, sprintf('terms-%s-v%d.pdf', StringUtil::slugify($workspace->getSlug()), $terms->getVersion()));
                file_put_contents($path, $pdf);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to generate Terms & Conditions PDF for export', [
                    'exception' => $e,
                    'workspaceId' => $workspaceId,
                ]);
            }
        }
    }

    private function refresh(AssetExport $export): AssetExport
    {
        return DoctrineUtil::findStrict($this->em, AssetExport::class, $export->getId());
    }

    private function getAssetRepository(): AssetRepository
    {
        /** @var AssetRepository $repository */
        $repository = $this->em->getRepository(Asset::class);

        return $repository;
    }

    private function getAssetRenditionRepository(): AssetRenditionRepository
    {
        /** @var AssetRenditionRepository $repository */
        $repository = $this->em->getRepository(AssetRendition::class);

        return $repository;
    }
}
