<?php

declare(strict_types=1);

namespace App\Api\Mapper\Input;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use Alchemy\MetadataManipulatorBundle\MetadataManipulator;
use App\Api\Model\Input\AttributeDefinitionInput;
use App\Attribute\AttributeTypeRegistry;
use App\Attribute\Type\AttributeTypeChangeService;
use App\Attribute\Type\EntityAttributeType;
use App\Consumer\Handler\Attribute\AttributeDefinitionReindexAssets;
use App\Consumer\Handler\Attribute\AttributeMigrateFromEntityList;
use App\Consumer\Handler\Attribute\AttributeMigrateToEntityList;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Workspace;
use App\Model\AssetTypeEnum;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Service\Metadata\WritableMetadataPolicy;
use PHPExiftool\Exception\TagUnknown;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

#[AsTaggedItem(index: AttributeDefinitionInput::class)]
class AttributeDefinitionInputMapper extends AbstractInputMapper implements InputMapperInterface
{
    public function __construct(
        private readonly AttributeTypeChangeService $attributeTypeChangeService,
        private readonly PostFlushStack $postFlushStack,
        private readonly LoggerInterface $logger,
        private readonly MetadataManipulator $metadataManipulator,
        private readonly WritableMetadataPolicy $writableMetadataPolicy,
        private readonly AttributeTypeRegistry $attributeTypeRegistry,
    ) {
    }

    /**
     * @param AttributeDefinitionInput $data
     */
    public function map(object $data, ?object $target, array $context = []): ?object
    {
        $isNew = null === $target;
        /** @var AttributeDefinition $object */
        $object = $target ?? new AttributeDefinition();

        $workspace = null;
        if ($data->workspace) {
            $workspace = $data->workspace;
        }

        if ($isNew) {
            if (!$workspace instanceof Workspace) {
                throw new BadRequestHttpException('Missing workspace');
            }

            if ($data->key) {
                /** @var AttributeDefinitionRepository $repository */
                $repository = $this->em->getRepository(AttributeDefinition::class);
                $attrDef = $repository->findByKey($data->key, $workspace->getId());

                if ($attrDef) {
                    $isNew = false;
                    $object = $attrDef;
                }
            }
        }

        if ($isNew) {
            $object->setWorkspace($workspace);
            $object->setKey($data->key);
        }

        if ($data->policy) {
            $object->setPolicy($data->policy);
        }
        if (null !== $data->allowInvalid) {
            $object->setAllowInvalid($data->allowInvalid);
        }
        if (null !== $data->fallback) {
            $object->setFallback($data->fallback);
        }
        if (null !== $data->initialValues) {
            $object->setInitialValues($data->initialValues);
        }
        if (null !== $data->readFromMetadata) {
            $object->setReadFromMetadata($data->readFromMetadata);
        }
        if (null !== $data->writeMetadata) {
            $object->setWriteMetadata($data->writeMetadata);
            foreach ($object->getWriteMetadata() ?? [] as $tag) {
                $this->assertWritableMetadataTag($tag);
            }
        }
        if (null !== $data->writeMetadataRenditions) {
            $object->setWriteMetadataRenditions($data->writeMetadataRenditions);
        }
        if (null !== $newType = $data->type) {
            $previousType = $object->getType();
            $object->setType($newType);
            if (null !== $previousType && $newType !== $previousType) {
                try {
                    $this->attributeTypeChangeService->handleTypeChange($previousType, $newType, $object);
                } catch (\InvalidArgumentException $e) {
                    throw new BadRequestHttpException($e->getMessage());
                }
                $object->setType($newType);
                $reindexAssets = false !== $data->reindexAssets;

                // The Entity migrations reindex the assets themselves, once the values are converted
                if (EntityAttributeType::NAME === $newType) {
                    $this->postFlushStack->addBusMessage(new AttributeMigrateToEntityList($object->getId(), $reindexAssets));
                } elseif (EntityAttributeType::NAME === $previousType) {
                    if (!$object->getEntityList()) {
                        $this->logger->alert('Attribute was changed from Entity type but has no entity list, skipping migration', [
                            'attributeId' => $object->getId(),
                            'newType' => $newType,
                        ]);
                        if ($reindexAssets) {
                            $this->postFlushStack->addBusMessage(new AttributeDefinitionReindexAssets($object->getId()));
                        }
                    } else {
                        $this->postFlushStack->addBusMessage(new AttributeMigrateFromEntityList($object->getId(), $object->getEntityList()->getId(), $reindexAssets));
                    }
                } elseif ($reindexAssets) {
                    $this->postFlushStack->addBusMessage(new AttributeDefinitionReindexAssets($object->getId()));
                }
            }
        }

        if (EntityAttributeType::NAME === $object->getType()) {
            if (null !== $data->entityList) {
                $object->setEntityList($data->entityList);
            }
            $this->mapHierarchyBinding($data, $object);
        } else {
            $object->setEntityList(null);
            $object->setEntityHierarchyDepthMin(null);
            $object->setEntityHierarchyDepthMax(null);
        }

        if (null !== $data->fillFromName) {
            $object->setFillFromName($data->fillFromName);
        }
        if (self::hasKey('aiPrompt', $data->aiPrompt, $context)) {
            $object->setAiPrompt($data->aiPrompt);
        }
        if (self::hasKey('namePriority', $data->namePriority, $context)) {
            $object->setNamePriority($data->namePriority);
        }
        if (false === $data->useAsName) {
            $object->setNamePriority(null);
        } elseif (true === $data->useAsName && !$object->isUseAsName()) {
            $object->setNamePriority(0);
        }

        if (null !== $data->fileType) {
            $object->setFileType($data->fileType);
        }
        if (null !== $data->searchable) {
            $object->setSearchable($data->searchable);
        }
        if (null !== $data->searchBoost) {
            $object->setSearchBoost($data->searchBoost);
        }
        if (null !== $data->suggest) {
            $object->setSuggest($data->suggest);
        }
        if (null !== $data->annotationsEnabled) {
            $object->setAnnotationsEnabled($data->annotationsEnabled);
        }
        if (null !== $data->enabled) {
            $object->setEnabled($data->enabled);
        }
        if (null !== $data->sortable) {
            $object->setSortable($data->sortable);
        }
        if (null !== $data->facetEnabled) {
            $object->setFacetEnabled($data->facetEnabled);
        }
        if (null !== $data->multiple) {
            $object->setMultiple($data->multiple);
        }
        $this->mapLimits($data, $object);
        if (null !== $data->editable) {
            $object->setEditable($data->editable);
        }
        if (null !== $data->editableInGui) {
            $object->setEditableInGui($data->editableInGui);
        }
        if (null !== $data->name) {
            $object->setName($data->name);
        }
        if (null !== $data->translatable) {
            $object->setTranslatable($data->translatable);
        }
        if (null !== $data->labels) {
            $object->setLabels($data->labels);
        }
        if (null !== $data->position) {
            $object->setPosition($data->position);
        }
        if (null !== $data->translations) {
            $object->setTranslations($data->translations);
        }
        if (null !== $data->target) {
            $object->setTarget(AssetTypeEnum::tryFrom($data->target) ?? AssetTypeEnum::Asset);
        }

        return $object;
    }

    private function mapHierarchyBinding(AttributeDefinitionInput $data, AttributeDefinition $object): void
    {
        if ($data->isProvided('entityHierarchyDepthMin')) {
            $object->setEntityHierarchyDepthMin($data->entityHierarchyDepthMin);
        }
        if ($data->isProvided('entityHierarchyDepthMax')) {
            $object->setEntityHierarchyDepthMax($data->entityHierarchyDepthMax);
        }
    }

    /**
     * Applied once the type and "multiple" are set: a bound that is not sent is kept as long as it still
     * has a meaning on the definition, and dropped otherwise.
     */
    private function mapLimits(AttributeDefinitionInput $data, AttributeDefinition $object): void
    {
        $type = $this->attributeTypeRegistry->getType((string) $object->getType());
        $applicable = [
            'Length' => $type?->supportsLengthLimits() ?? true,
            'Value' => $type?->supportsValueLimits() ?? true,
            'Entries' => $object->isMultiple(),
        ];

        foreach ($applicable as $limit => $isApplicable) {
            foreach (['min', 'max'] as $bound) {
                $property = $bound.$limit;
                $setter = 'set'.ucfirst($property);
                if ($data->isProvided($property)) {
                    $object->{$setter}($data->{$property});
                } elseif (!$isApplicable) {
                    $object->{$setter}(null);
                }
            }
        }
    }

    private function assertWritableMetadataTag(string $tag): void
    {
        try {
            $tagGroupId = $this->metadataManipulator->createTagGroup($tag)->getId();
        } catch (TagUnknown) {
            throw new BadRequestHttpException(sprintf('Unknown metadata tag "%s"', $tag));
        }

        try {
            $this->writableMetadataPolicy->assertWritable($tagGroupId);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
    }
}
