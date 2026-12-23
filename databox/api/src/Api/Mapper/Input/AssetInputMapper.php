<?php

declare(strict_types=1);

namespace App\Api\Mapper\Input;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Api\Model\Input\AssetInput;
use App\Api\Model\Input\AssetRelationshipInput;
use App\Api\Processor\WithOwnerIdProcessorTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRelationship;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Model\MediaClip;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetManager;
use App\Service\Asset\Attribute\AssetNameFiller;
use App\Service\Asset\StoryCoverManager;
use App\Service\Clip\ClipFamily;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[AsTaggedItem(index: AssetInput::class)]
class AssetInputMapper extends AbstractFileInputMapper implements InputMapperInterface
{
    use WithOwnerIdProcessorTrait;
    use AttributeInputTrait;

    final public const string CONTEXT_CREATION_MICRO_TIME = 'micro_time';
    /**
     * Never update the asset of the same key: the creation fails on the unique key instead.
     */
    final public const string CONTEXT_CREATE_ONLY = 'create_only';
    /**
     * A File already stored on the main storage, given by a trusted caller (never by a request),
     * which becomes the source of the asset: an asset import transfers it from a remote inbox.
     */
    final public const string CONTEXT_SOURCE_FILE = 'source_file';

    public function __construct(
        private readonly AttributeInputMapper $attributeInputProcessor,
        private readonly AssetManager $assetManager,
        private readonly AssetRenditionInputMapper $renditionInputMapper,
        private readonly AssetNameFiller $assetNameFiller,
        private readonly StoryCoverManager $storyCoverManager,
    ) {
    }

    /**
     * @param AssetInput $data
     *
     * @return Asset
     */
    public function map(object $data, ?object $target, array $context = []): ?object
    {
        $workspace = null;
        if ($data->workspace) {
            $workspace = $data->workspace;
        } elseif (null !== $data->collection) {
            $workspace = $data->collection->getWorkspace();
        }

        $isNew = null === $target;
        /** @var Asset $object */
        $object = $target ?? new Asset(
            $context[self::CONTEXT_CREATION_MICRO_TIME] ?? null,
            $data->sequence
        );

        if ($isNew && !($context[self::CONTEXT_CREATE_ONLY] ?? false)) {
            if ($workspace instanceof Workspace && $data->key) {
                $asset = $this->em->getRepository(Asset::class)
                    ->findOneBy([
                        'key' => $data->key,
                        'workspace' => $workspace->getId(),
                    ]);

                if ($asset) {
                    // The POST operation only checks CREATE on the container:
                    // upserting an existing asset by its key requires EDIT on it.
                    if (!$this->isGranted(AbstractVoter::EDIT, $asset)) {
                        throw new AccessDeniedHttpException(sprintf('Not allowed to update asset with key "%s"', $data->key));
                    }

                    $isNew = false;
                    $object = $asset;
                }
            }
        }

        // Before anything is stored: completing a multipart upload writes its object on S3.
        if (null !== $data->expectedSourceId && $object->getSource()?->getId() !== $data->expectedSourceId) {
            throw new ConflictHttpException('The source file of the asset has changed');
        }

        if ($data->trackingId) {
            $object->setTrackingId($data->trackingId);
        }

        if ($data->externalId) {
            $object->setExternalId($data->externalId);
        }

        if (null !== $data->getExtraMetadata()) {
            $object->setExtraMetadata($data->getExtraMetadata());
        }

        if ($isNew) {
            $object->setWorkspace($workspace);
            if (null !== $ownerId = $this->getInputOwnerId($data)) {
                $object->setOwnerId($ownerId);
            }

            if ($data->key) {
                $object->setKey($data->key);
            }

            if (null !== $data->collection) {
                if ($data->collection->getWorkspaceId() !== $workspace?->getId()) {
                    throw new BadRequestHttpException('The collection does not belong to the workspace of the asset');
                }
                if (null === $object->getReferenceCollection()) {
                    $object->setReferenceCollection($data->collection);
                }
                $object->addToCollection($data->collection, extraMetadata: $data->relationExtraMetadata);
            }

            // Checked before anything is stored, the uploaded file included: completing a
            // multipart upload writes its object on S3, which nothing would reference.
            $this->processOwnerId($object);
            if (!$this->isGranted(AbstractVoter::CREATE, $object)) {
                throw new AccessDeniedException('Not allowed to create an asset here');
            }

            // Even without attributes: a new asset may miss a mandatory one
            if ($workspace instanceof Workspace) {
                $this->assignAttributes($workspace->getId(), $this->attributeInputProcessor, $object, $data->attributes ?? [], $context, (bool) $data->isStory);
            }

            if ($data->relationship) {
                $this->handleRelationship($data->relationship, $object);
            }
        }

        if (null !== $data->name && null !== $object->getWorkspace()) {
            $this->assetNameFiller->fillName($object, $data->name);
        }

        $file = $context[self::CONTEXT_SOURCE_FILE] ?? null;
        if (!$file instanceof File) {
            $file = $this->handleFile($data, $object);
        }
        if (null !== $file) {
            $this->renditionManager->resetAssetRenditions($object);
            $this->assetManager->assignNewAssetSourceFile($object, $file);
        }

        // After the source change, which removes the region of interest
        if (self::hasKey('roi', $data->roi, $context)) {
            $roi = MediaClip::fromArray($data->roi?->toArray());
            if (null !== $roi) {
                ClipFamily::assertApplicable($roi, $object->getSource()?->getType());
            }
            $object->setRoi($roi?->toArray());
        }

        if (!empty($data->renditions)) {
            foreach ($data->renditions as $renditionInput) {
                $rendition = $this->renditionInputMapper->map($renditionInput, null, ['asset' => $object]
                );
                $this->em->persist($rendition);
            }
        }

        $this->renditionManager->deleteScheduledRenditions();

        $object = $this->processOwnerId($object);

        if ($isNew && $data->isStory) {
            $this->assetManager->turnIntoStory($object);
            $this->addStoryItems($object, $data->storyAssets ?? [], $data->storyCover);
        } elseif (!empty($data->storyAssets) || null !== $data->storyCover) {
            throw new BadRequestHttpException('"storyAssets" and "storyCover" are only allowed when creating a story.');
        }

        $this->transformPrivacy($data, $object);

        return $object;
    }

    /**
     * @param string[] $assetIds
     */
    private function addStoryItems(Asset $story, array $assetIds, ?string $coverId): void
    {
        if (null !== $coverId && !in_array($coverId, $assetIds, true)) {
            throw new BadRequestHttpException('"storyCover" must be one of "storyAssets".');
        }
        if (null !== $coverId && null !== $story->getSource()) {
            throw new BadRequestHttpException('A story cannot have both a source file and a "storyCover".');
        }

        $storyCollection = $story->getStoryCollection();
        foreach (DoctrineUtil::findReferences($this->em->getRepository(Asset::class), $assetIds, 'storyAssets') as $asset) {
            $assetId = $asset->getId();
            if (!$this->isGranted(AbstractVoter::READ, $asset)) {
                throw new AccessDeniedHttpException(sprintf('Cannot read asset "%s"', $assetId));
            }
            if ($asset->getWorkspaceId() !== $story->getWorkspaceId()) {
                throw new BadRequestHttpException(sprintf('Asset "%s" does not belong to the story workspace', $assetId));
            }

            $this->em->persist($asset->addToCollection($storyCollection));

            if ($assetId === $coverId) {
                $this->storyCoverManager->setCover($story, $asset);
            }
        }
    }

    private function handleFile(AssetInput $data, Asset $asset): ?File
    {
        $workspace = $asset->getWorkspace();
        if (null === $workspace) {
            // Will API will respond 422
            return null;
        }

        return $this->handleSource($data->sourceFile, $workspace)
            ?? $this->handleFromFile($data->sourceFileId, $workspace)
            ?? $this->handleUpload($data->multipart, $workspace);
    }

    private function handleRelationship(AssetRelationshipInput $input, Asset $asset): void
    {
        if (null === $input->source) {
            throw new BadRequestHttpException('Missing relationship "source"');
        }

        $rel = new AssetRelationship();
        $rel->setTarget($asset);
        $rel->setSource($this->getRelated(Asset::class, $input->source, $asset));

        if ($input->sourceFileId) {
            $rel->setSourceFile($this->getRelated(File::class, $input->sourceFileId, $asset));
        }
        if ($input->integration) {
            $rel->setIntegration($this->getRelated(WorkspaceIntegration::class, $input->integration, $asset));
        }

        $rel->setType($input->type);

        $this->em->persist($rel);
    }

    /**
     * An item the user cannot read is answered as an unknown one. An integration without
     * workspace is an instance-wide one, which any workspace can relate to.
     *
     * @template T of Asset|File|WorkspaceIntegration
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function getRelated(string $class, string $id, Asset $asset): object
    {
        $object = $this->getEntity($class, $id);
        if (!$this->isGranted(AbstractVoter::READ, $object)) {
            throw new BadRequestHttpException(sprintf('%s "%s" not found', $class, $id));
        }

        $workspace = $object->getWorkspace();
        $isInstanceWide = null === $workspace && $object instanceof WorkspaceIntegration;
        if (!$isInstanceWide && $workspace?->getId() !== $asset->getWorkspaceId()) {
            throw new BadRequestHttpException(sprintf('%s "%s" does not belong to the asset workspace', $class, $id));
        }

        return $object;
    }
}
