<?php

declare(strict_types=1);

namespace App\Api\Serializer;

use ApiPlatform\JsonLd\AnonymousContextBuilderInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use ApiPlatform\Metadata\Util\ClassInfoTrait;
use App\Api\Mapper\Output\OutputMapperRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Contracts\Service\ResetInterface;

/**
 * - Output DTOs are typed as the resource they were built from.
 * - API Platform builds the full "@context" of an output DTO (iterating every
 *   property metadata) for each normalized object, then drops it when the object
 *   is a collection member or an embedded relation ("has_context").
 *   On a page of 50 assets this happens ~1200 times per request.
 *   This decorator short-circuits that case and only emits "@type" / "@id".
 */
#[AsDecorator('api_platform.jsonld.context_builder')]
final class FastAnonymousContextBuilder implements AnonymousContextBuilderInterface, ResetInterface
{
    use ClassInfoTrait;

    /**
     * The decorated Doctrine resource metadata factory sits above the metadata cache
     * and rebuilds every operation on each call: the short name is read once per class.
     *
     * @var array<string, string|null>
     */
    private array $shortNames = [];

    public function __construct(
        #[AutowireDecorated]
        private readonly AnonymousContextBuilderInterface $decorated,
        private readonly IriConverterInterface $iriConverter,
        private readonly ResourceMetadataCollectionFactoryInterface $resourceMetadataFactory,
        private readonly OutputMapperRegistry $outputMapperRegistry,
    ) {
    }

    public function reset(): void
    {
        $this->shortNames = [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getBaseContext(int $referenceType = UrlGeneratorInterface::ABS_PATH): array
    {
        return $this->decorated->getBaseContext($referenceType);
    }

    /**
     * @return array<string, mixed>
     */
    public function getEntrypointContext(int $referenceType = UrlGeneratorInterface::ABS_PATH): array
    {
        return $this->decorated->getEntrypointContext($referenceType);
    }

    /**
     * @return array<string, mixed>
     */
    public function getResourceContext(string $resourceClass, int $referenceType = UrlGeneratorInterface::ABS_PATH): array
    {
        return $this->decorated->getResourceContext($resourceClass, $referenceType);
    }

    public function getResourceContextUri(string $resourceClass, int $referenceType = UrlGeneratorInterface::ABS_PATH): string
    {
        return $this->decorated->getResourceContextUri($resourceClass, $referenceType);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAnonymousResourceContext(object $object, array $context = [], int $referenceType = UrlGeneratorInterface::ABS_PATH): array
    {
        $resourceType = $this->getResourceType($object);

        if (!($context['has_context'] ?? false)) {
            $jsonLdContext = $this->decorated->getAnonymousResourceContext($object, $context, $referenceType);
            if (null !== $resourceType) {
                $jsonLdContext['@type'] = $resourceType;
            }

            return $jsonLdContext;
        }

        // Same output as the decorated builder minus the discarded "@context" part.
        $jsonLdContext = ['@type' => $resourceType ?? $this->getType($object, $context)];

        if (isset($context['iri'])) {
            $jsonLdContext['@id'] = $context['iri'];
        } elseif (true === ($context['gen_id'] ?? true)) {
            $jsonLdContext['@id'] = $this->iriConverter->getIriFromResource($object);
        }

        return $jsonLdContext;
    }

    private function getResourceType(object $object): ?string
    {
        $source = $this->outputMapperRegistry->getSource($object);
        if (null === $source) {
            return null;
        }

        $class = $this->getObjectClass($source);

        if (!\array_key_exists($class, $this->shortNames)) {
            $this->shortNames[$class] = $this->resourceMetadataFactory->create($class)[0]->getShortName();
        }

        return $this->shortNames[$class];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getType(object $object, array $context): string
    {
        $types = $context['types'] ?? null;
        if (\is_array($types) && 1 === \count($types)) {
            return $types[0];
        }

        return isset($context['operation'])
            ? $context['operation']->getShortName()
            : (new \ReflectionClass($this->getObjectClass($object)))->getShortName();
    }
}
