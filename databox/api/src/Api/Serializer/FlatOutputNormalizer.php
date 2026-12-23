<?php

declare(strict_types=1);

namespace App\Api\Serializer;

use ApiPlatform\Metadata\Exception\PropertyNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use App\Api\Mapper\Output\OutputMapperRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyInfo\PropertyReadInfo;
use Symfony\Component\PropertyInfo\PropertyReadInfoExtractorInterface;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Normalizes the FlatOutputInterface DTOs of a response without running the API
 * Platform item normalizer on each of them: on a page of 50 assets, it spends most of
 * the serialization time resolving, for each of the ~1300 attributes and ~300 files,
 * collections and workspaces, the same properties, groups and relation contexts.
 *
 * Nothing of its behaviour is reimplemented. The first DTO holding a given relation
 * (the definition of an attribute...) goes through the API Platform normalizer, and
 * what it answered is replayed on the next ones: the "@type", the normalized relation,
 * and the properties allowed by the serialization groups, read as they are. That first
 * result is also compared with its own replay: nothing is replayed before such a comparison
 * has matched, and on any difference (name converter, unreadable property, new context
 * option...), the class is left to the API Platform normalizer for the rest of the
 * response. What is decided object by object cannot be
 * checked that way: a class with a secured property is never replayed.
 *
 * A DTO holding a value that cannot be replayed (an object that is neither a date, an
 * enum nor a learned relation, any value in a property with its own context or
 * depth) goes through the API Platform normalizer as well.
 *
 * Runs right before EmbeddedOutputNormalizer, which hands over the mapped DTOs.
 */
#[AutoconfigureTag('serializer.normalizer', ['priority' => -888])]
final class FlatOutputNormalizer implements NormalizerInterface, NormalizerAwareInterface, ResetInterface
{
    use NormalizerAwareTrait;

    private const string FORMAT_JSONLD = 'jsonld';
    private const string FORMAT_JSON = 'json';

    /**
     * The context options changing the shape of a normalized object, never set on the
     * embedded resources of a response.
     */
    private const array UNSUPPORTED_CONTEXT = [
        'attributes',
        'ignored_attributes',
        'ignored_groups',
        'enable_default_groups',
        'callbacks',
        'enable_max_depth',
        'preserve_empty_objects',
        'skip_uninitialized_values',
        'item_uri_template',
        'types',
        'force_iri_generation',
        'force_resource_class',
        'api_empty_resource_as_iri',
    ];

    /**
     * The plans of each response being serialized, by output class, format and groups.
     *
     * @var \WeakMap<object, \ArrayObject<string, FlatOutputPlan>>
     */
    private \WeakMap $plans;

    /**
     * The DTOs being normalized by the API Platform normalizer.
     *
     * @var \WeakMap<object, true>
     */
    private \WeakMap $delegated;

    public function __construct(
        private readonly ClassMetadataFactoryInterface $classMetadataFactory,
        private readonly PropertyAccessorInterface $propertyAccessor,
        private readonly PropertyReadInfoExtractorInterface $readInfoExtractor,
        private readonly PropertyMetadataFactoryInterface $propertyMetadataFactory,
        private readonly IriConverterInterface $iriConverter,
        private readonly OutputMapperRegistry $outputMapperRegistry,
    ) {
        $this->plans = new \WeakMap();
        $this->delegated = new \WeakMap();
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $plan = $this->getPlan($data, $format, $context);
        if ($plan->verified && null !== $normalized = $this->replay($plan, $data, $format, $context)) {
            return $normalized;
        }

        $this->delegated[$data] = true;
        try {
            $normalized = $this->normalizer->normalize($data, $format, $context);
        } finally {
            unset($this->delegated[$data]);
        }

        $this->learn($plan, $data, $normalized, $format, $context);

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if (!$data instanceof FlatOutputInterface || isset($this->delegated[$data])) {
            return false;
        }

        // An embedded object or a collection member: the root of a JSON-LD response carries its "@context"
        if (self::FORMAT_JSON !== $format && (self::FORMAT_JSONLD !== $format || !isset($context['jsonld_has_context']))) {
            return false;
        }

        if (!\is_object($context['resources'] ?? null) || null === $this->outputMapperRegistry->getSource($data)) {
            return false;
        }

        $output = $context['output'] ?? [];
        if ($data::class !== ($output['class'] ?? null)) {
            return false;
        }
        foreach ($output as $option => $value) {
            if ('class' !== $option && !('gen_id' === $option && true === $value) && !('iri' === $option && null === $value)) {
                return false;
            }
        }

        foreach (self::UNSUPPORTED_CONTEXT as $option) {
            if (isset($context[$option])) {
                return false;
            }
        }

        return true;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [FlatOutputInterface::class => false];
    }

    public function reset(): void
    {
        $this->plans = new \WeakMap();
        $this->delegated = new \WeakMap();
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|null null when the API Platform normalizer is needed
     */
    private function replay(FlatOutputPlan $plan, object $data, ?string $format, array $context): ?array
    {
        if (null === $plan->properties) {
            return null;
        }

        $normalized = [];
        if (self::FORMAT_JSONLD === $format) {
            if (null === $plan->type) {
                return null;
            }
            $iri = $this->iriConverter->getIriFromResource($data);
            $normalized['@type'] = $plan->type;
            $normalized['@id'] = $iri;
            // The list of the resources of the response, as the API Platform normalizer fills it
            $context['resources'][$iri] = $iri;
        }

        $skipNull = true === ($context['skip_null_values'] ?? false);
        foreach ($plan->properties as $property => $access) {
            try {
                $value = $this->read($data, $property, $access);
            } catch (UninitializedPropertyException|\Error) {
                // Left to the object normalizers, which skip or report it
                return null;
            }

            if (null === $value) {
                if (!$skipNull) {
                    $normalized[$property] = null;
                }
            } elseif (isset($plan->nullOnly[$property])) {
                return null;
            } elseif (\is_scalar($value)) {
                $normalized[$property] = $value;
            } elseif ($value instanceof \DateTimeInterface || $value instanceof \BackedEnum) {
                $normalized[$property] = $this->normalizer->normalize($value, $format, $context);
            } elseif (\is_array($value)) {
                if (null === $value = $this->normalizeArray($value, $format, $context)) {
                    return null;
                }
                $normalized[$property] = $value;
            } elseif (\is_object($value) && isset($plan->relations[$property][$value])) {
                $normalized[$property] = $plan->relations[$property][$value];
            } else {
                return null;
            }
        }

        return $normalized;
    }

    /**
     * Remembers what the API Platform normalizer answered for a DTO, and gives up on
     * its class when replaying it gives something else.
     *
     * @param array<string, mixed> $context
     */
    private function learn(FlatOutputPlan $plan, object $data, mixed $normalized, ?string $format, array $context): void
    {
        if (null === $plan->properties) {
            return;
        }

        if (!\is_array($normalized)) {
            $plan->properties = null;

            return;
        }

        if (self::FORMAT_JSONLD === $format) {
            if (!\is_string($normalized['@type'] ?? null)) {
                $plan->properties = null;

                return;
            }
            $plan->type = $normalized['@type'];
        }

        foreach ($plan->properties as $property => $access) {
            try {
                $value = $this->read($data, $property, $access);
            } catch (UninitializedPropertyException|\Error) {
                continue;
            }

            // Only the relations normalized once per response give the same result whatever the DTO leading to them
            if (
                \is_object($value)
                && \array_key_exists($property, $normalized)
                && null !== $normalized[$property]
                && is_a($this->outputMapperRegistry->getOutputClass($value) ?? '', CacheableEmbeddedOutputInterface::class, true)
            ) {
                $plan->relations[$property] ??= new \WeakMap();
                $plan->relations[$property][$value] = $normalized[$property];
            }
        }

        $replayed = $this->replay($plan, $data, $format, $context);
        if (null === $replayed) {
            return;
        }
        if ($replayed !== $normalized) {
            $plan->properties = null;
            $plan->relations = [];

            return;
        }
        $plan->verified = true;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getPlan(object $data, ?string $format, array $context): FlatOutputPlan
    {
        $response = $context['resources'];
        $plans = $this->plans[$response] ??= new \ArrayObject();

        $groups = $context['groups'] ?? [];
        $groups = \is_scalar($groups) ? [(string) $groups] : $groups;
        $key = $data::class.'|'.$format.'|'.implode(',', $groups);

        return $plans[$key] ??= $this->createPlan($data::class, $groups);
    }

    /**
     * Reads a property as the property accessor of the object normalizers does, without
     * resolving again how on each object.
     */
    private function read(object $data, string $property, ?string $access): mixed
    {
        if (null === $access) {
            return $this->propertyAccessor->getValue($data, $property);
        }

        return '' === $access ? $data->{$property} : $data->{$access}();
    }

    /**
     * The properties of the serialization groups, as the object normalizers read them,
     * unless one of them is exposed in a way that cannot be replayed.
     *
     * @param class-string $class
     * @param string[]     $groups
     */
    private function createPlan(string $class, array $groups): FlatOutputPlan
    {
        // Without groups, the properties come from the reflection of the object
        if ([] === $groups) {
            return new FlatOutputPlan(null);
        }

        $all = \in_array('*', $groups, true);
        $properties = [];
        $nullOnly = [];
        foreach ($this->classMetadataFactory->getMetadataFor($class)->getAttributesMetadata() as $metadata) {
            if ($metadata->isIgnored() || (!$all && [] === array_intersect($metadata->getGroups(), $groups))) {
                continue;
            }

            if (
                !$metadata instanceof AttributeMetadata
                || [] !== $metadata->getSerializedNames()
                || [] !== $metadata->getSerializedPaths()
                || $this->isSecured($class, $metadata->getName())
            ) {
                return new FlatOutputPlan(null);
            }

            $property = $metadata->getName();
            $contexts = $metadata->getNormalizationContexts();
            foreach ($contexts as $context) {
                if (\array_key_exists(AbstractObjectNormalizer::SKIP_NULL_VALUES, $context)) {
                    return new FlatOutputPlan(null);
                }
            }

            // Its context and its depth only matter to a value that gets normalized
            if ([] !== $contexts || null !== $metadata->getMaxDepth()) {
                $nullOnly[$property] = true;
            }

            $properties[$property] = $this->getAccess($class, $property);
        }

        return new FlatOutputPlan($properties, $nullOnly);
    }

    /**
     * API Platform grants a secured property object by object.
     *
     * @param class-string $class
     */
    private function isSecured(string $class, string $property): bool
    {
        try {
            $metadata = $this->propertyMetadataFactory->create($class, $property);
        } catch (PropertyNotFoundException) {
            return false;
        }

        return null !== $metadata->getSecurity() || null !== $metadata->getPolicy();
    }

    /**
     * How the property accessor reads a property: the name of its getter, an empty
     * string for a public property, null when only the accessor can tell.
     *
     * @param class-string $class
     */
    private function getAccess(string $class, string $property): ?string
    {
        $info = $this->readInfoExtractor->getReadInfo($class, $property, [
            'enable_getter_setter_extraction' => true,
            'enable_magic_methods_extraction' => 0,
            'enable_constructor_extraction' => false,
        ]);

        if (null === $info || $info->isStatic() || PropertyReadInfo::VISIBILITY_PUBLIC !== $info->getVisibility()) {
            return null;
        }

        return match ($info->getType()) {
            PropertyReadInfo::TYPE_METHOD => $info->getName(),
            PropertyReadInfo::TYPE_PROPERTY => $info->getName() === $property ? '' : null,
            default => null,
        };
    }

    /**
     * @param array<mixed>         $value
     * @param array<string, mixed> $context
     *
     * @return array<mixed>|null null when the array holds something else than scalars and dates
     */
    private function normalizeArray(array $value, ?string $format, array $context): ?array
    {
        foreach ($value as $key => $item) {
            if (null === $item || \is_scalar($item)) {
                continue;
            }

            if (\is_array($item)) {
                $item = $this->normalizeArray($item, $format, $context);
            } elseif ($item instanceof \DateTimeInterface) {
                $item = $this->normalizer->normalize($item, $format, $context);
            } else {
                $item = null;
            }

            if (null === $item) {
                return null;
            }
            $value[$key] = $item;
        }

        return $value;
    }
}
