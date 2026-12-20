<?php

declare(strict_types=1);

namespace App\Elasticsearch\Listener;

use App\Attribute\AttributeInterface;
use App\Attribute\AttributeTypeRegistry;
use App\Attribute\IndexableLocales;
use App\Attribute\Type\EntityAttributeType;
use App\Elasticsearch\AssetIndexPreloader;
use App\Elasticsearch\AssetPermissionComputer;
use App\Elasticsearch\BuiltInAttribute\FileIdBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\PositionBuiltInAttribute;
use App\Elasticsearch\Mapping\FieldNameResolver;
use App\Elasticsearch\Suggestion\SuggestionLocales;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Repository\Core\AttributeRepository;
use App\Service\Asset\Attribute\AttributesResolver;
use App\Service\Asset\Attribute\Index\AttributeIndex;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Event\PostTransformEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class AssetPostTransformListener implements EventSubscriberInterface
{
    /**
     * Longer values are not worth suggesting (kept in sync with the "ignore_above" of the mapping).
     */
    public const int SUGGESTION_MAX_LENGTH = 300;

    /**
     * Longer values cannot be matched (kept in sync with the "ignore_above" of the mapping): not worth storing.
     */
    public const int VALUE_MAX_LENGTH = 512;

    public function __construct(
        private AssetPermissionComputer $assetPermissionComputer,
        private AttributeTypeRegistry $attributeTypeRegistry,
        private FieldNameResolver $fieldNameResolver,
        private AttributesResolver $attributesResolver,
        private EntityManagerInterface $em,
        private AssetIndexPreloader $preloader,
    ) {
    }

    public function hydrateDocument(PostTransformEvent $event): void
    {
        if (!($asset = $event->getObject()) instanceof Asset) {
            return;
        }

        $document = $event->getDocument();

        $permFields = $this->assetPermissionComputer->getAssetPermissionFields($asset);
        foreach ($permFields->toDocument() as $key => $value) {
            $document->set($key, $value);
        }

        $document->set('renditions', $this->preloader->getRenditionDefinitionIds($asset->getId()));
        $document->set(PositionBuiltInAttribute::ES_FIELD, $this->compileCollectionPositions($asset));

        $fileIds = $this->preloader->getFileVersionFileIds($asset->getId());
        if (null !== $sourceId = $asset->getSource()?->getId()) {
            array_unshift($fileIds, $sourceId);
        }
        $document->set(FileIdBuiltInAttribute::getName(), [] !== $fileIds ? array_values(array_unique($fileIds)) : null);

        $embedding = $this->preloader->getEmbedding($asset->getId());
        if (null !== $embedding) {
            $document->set('embedding', $embedding['vector']);
            $document->set('embeddingModel', $embedding['model']);
        }

        $attributeIndex = $this->attributesResolver->resolveAssetAttributes($asset, false);

        $attrs = $this->compileAttributes($attributeIndex);
        // Wrap in an array to force replacing the whole field
        $document->set(AttributeInterface::ATTRIBUTES_FIELD, !empty($attrs) ? [$attrs] : null);

        $suggestions = $this->compileSuggestions($attributeIndex);
        $document->set(AttributeInterface::SUGGESTIONS_FIELD, !empty($suggestions) ? $suggestions : null);

        $values = $this->compileAttributeValues($asset);
        $document->set(AttributeInterface::VALUES_FIELD, !empty($values) ? $values : null);

        $declined = $this->preloader->getDeclinedValues($asset->getId());
        $document->set(AttributeInterface::DECLINED_VALUES_FIELD, !empty($declined) ? $declined : null);

        // Not ready yet
        //        $storyAttrs = [];
        //        foreach ($asset->getCollections() as $collectionAsset) {
        //            if (null !== $storyAsset = $collectionAsset->getCollection()->getStoryAsset()) {
        //                if (!isset($storyAttrs[$storyAsset->getId()])) {
        //                    $subAttrs = $this->compileAttributes($this->attributesResolver->resolveAssetAttributes($storyAsset, false));
        //                    if (!empty($subAttrs)) {
        //                        $storyAttrs[] = $subAttrs;
        //                    }
        //                }
        //            }
        //        }
        //        $document->set(AttributeInterface::STORY_ATTRIBUTES_FIELD, !empty($storyAttrs) ? $storyAttrs : null);
    }

    /**
     * The rank of the asset in each of its collections, so that a search narrowed
     * down to one collection or story can sort on it.
     *
     * @return list<array{collection: string, position: int}>
     */
    private function compileCollectionPositions(Asset $asset): array
    {
        $positions = [];
        foreach ($asset->getCollections() as $collectionAsset) {
            $positions[] = [
                'collection' => $collectionAsset->getCollection()->getId(),
                'position' => $collectionAsset->getPosition() ?? 0,
            ];
        }

        return $positions;
    }

    /**
     * @return array<array<string, mixed>> the values by locale and field
     */
    private function compileAttributes(AttributeIndex $attributeIndex): array
    {
        $data = [];

        foreach ($attributeIndex->getDefinitions() as $definitionIndex) {
            $definition = $definitionIndex->getDefinition();
            $isMultiple = $definition->isMultiple();
            $type = $this->attributeTypeRegistry->getStrictType($definition->getType());
            $fieldName = null;
            $workspaceLocales = $definition->getWorkspace()->getEnabledLocales();

            foreach ($definitionIndex->getLocales() as $l => $a) {
                // A value in a locale the workspace does not enable keeps its own locale
                // (Attribute::getNearestWorkspaceLocale()): any such locale would add fields to
                // the mapping shared by every workspace.
                if (!$type->supportsTranslations() && !IndexableLocales::isIndexable((string) $l, $workspaceLocales)) {
                    continue;
                }

                $v = null;
                if ($isMultiple) {
                    if (!empty($a)) {
                        $v = array_map(
                            fn (Attribute $v): mixed => $type->normalizeElasticsearchValue($v->getValue()),
                            array_filter($a, fn (Attribute $v): bool => !$v->isInvalid())
                        );
                    }
                } else {
                    assert($a instanceof Attribute);
                    if ($a->isInvalid()) {
                        continue;
                    }
                    $v = $a->getValue();
                    if (null !== $v) {
                        $v = $type->normalizeElasticsearchValue($v);
                    }
                }

                if (
                    null !== $v
                    && (!is_array($v) || !empty($v))
                ) {
                    $fieldName ??= $this->fieldNameResolver->getFieldNameFromDefinition($definition);

                    if ($type->supportsTranslations()) {
                        if ($isMultiple) {
                            foreach ($v as $item) {
                                if (is_array($item)) {
                                    foreach ($item as $locale => $translation) {
                                        $data[$locale][$fieldName] ??= [];
                                        $data[$locale][$fieldName][] = $translation;
                                    }
                                }
                            }
                        } else {
                            foreach ($v as $locale => $translation) {
                                $data[$locale][$fieldName] = $translation;
                            }
                        }
                    } else {
                        $data[$l][$fieldName] = $v;
                    }
                }
            }
        }

        return $data;
    }

    /**
     * One entry per attribute row stored for the asset, whatever its origin or validity, with its raw
     * value (an entity value is the entity ID, approved or not), for GET /attributes?definition=
     * (see AttributeValueSearch). The fallback values computed on the fly have no row: they are left out.
     *
     * @return list<array{attributeId: string, definitionId: string, value?: string, origin: int, validated: bool, originVendor?: string}>
     */
    private function compileAttributeValues(Asset $asset): array
    {
        $values = [];
        /** @var AttributeRepository $attributeRepository */
        $attributeRepository = $this->em->getRepository(Attribute::class);
        /** @var Attribute $attribute */
        foreach ($attributeRepository->getCachedAssetAttributes($asset->getId()) as $attribute) {
            $entry = [
                'attributeId' => $attribute->getId(),
                'definitionId' => $attribute->getDefinition()->getId(),
                'origin' => $attribute->getOrigin(),
                'validated' => $attribute->isValidated(),
            ];
            if (null !== $vendor = $attribute->getOriginVendor()) {
                $entry['originVendor'] = $vendor;
            }
            $value = $attribute->getValue();
            if (null !== $value && mb_strlen($value) <= self::VALUE_MAX_LENGTH) {
                $entry['value'] = $value;
            }
            $values[] = $entry;
        }

        return $values;
    }

    /**
     * Distinct values of the asset, one entry per (definition, locale, value), for the
     * search-as-you-type suggestions (see SuggestionSearch). They are deduplicated per asset so
     * that the suggestion aggregation counts assets. Which definitions and locales actually get
     * suggested (the "suggest" flag, the permissions, the user locale) is decided at query time.
     *
     * Translatable values keep the workspace locale of their attribute ("_" when untranslated).
     * Entities get one label per suggestion locale of the workspace, their translation for that
     * locale falling back to the base label, so that the query can select exactly one per entity.
     *
     * @return list<array{definitionId: string, locale: string, value: string, entityId?: string}>
     */
    private function compileSuggestions(AttributeIndex $attributeIndex): array
    {
        $suggestions = [];

        foreach ($attributeIndex->getDefinitions() as $definitionIndex) {
            $definition = $definitionIndex->getDefinition();
            $type = $this->attributeTypeRegistry->getStrictType($definition->getType());
            if (!$type->supportsSuggest()) {
                continue;
            }

            $definitionId = $definition->getId();
            $isTranslatable = $type->isLocaleAware() && $definition->isTranslatable();
            $entityLocales = $type instanceof EntityAttributeType ? SuggestionLocales::ofWorkspace($definition->getWorkspace()) : [];

            foreach ($definitionIndex->getLocales() as $locale => $attributes) {
                foreach ($attributes instanceof Attribute ? [$attributes] : $attributes as $attribute) {
                    if ($attribute->isInvalid()) {
                        continue;
                    }

                    if ($type instanceof EntityAttributeType) {
                        $entity = $type->getEntityFromValue($attribute->getValue());
                        if (null === $entity) {
                            continue;
                        }

                        foreach ($type->getSuggestionLabels($entity, $entityLocales) as $entityLocale => $label) {
                            $this->addSuggestion($suggestions, $definitionId, $entityLocale, $label, $entity->getId());
                        }

                        continue;
                    }

                    $this->addSuggestion(
                        $suggestions,
                        $definitionId,
                        $isTranslatable ? (string) $locale : AttributeInterface::NO_LOCALE,
                        $attribute->getValue(),
                    );
                }
            }
        }

        return array_values($suggestions);
    }

    /**
     * @param array<string, array{definitionId: string, locale: string, value: string, entityId?: string}> $suggestions
     */
    private function addSuggestion(array &$suggestions, string $definitionId, string $locale, ?string $value, ?string $entityId = null): void
    {
        if (null === $value || '' === $value || mb_strlen($value) > self::SUGGESTION_MAX_LENGTH) {
            return;
        }

        $suggestion = [
            'definitionId' => $definitionId,
            'locale' => $locale,
            'value' => $value,
        ];
        if (null !== $entityId) {
            $suggestion['entityId'] = $entityId;
        }

        $suggestions[$definitionId.':'.$locale.':'.$value] = $suggestion;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PostTransformEvent::class => 'hydrateDocument',
        ];
    }
}
