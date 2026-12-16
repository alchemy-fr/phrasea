<?php

declare(strict_types=1);

namespace App\Api\Serializer;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use App\Api\Mapper\Output\OutputMapperRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * An output DTO is identified by the IRI of the resource it was built from.
 *
 * That IRI only depends on the resource: it is computed once, the JSON-LD context
 * builder and the item normalizer asking for it one after the other for each
 * normalized DTO.
 */
#[AsDecorator('api_platform.symfony.iri_converter')]
final class OutputIriConverter implements IriConverterInterface
{
    /**
     * The IRIs of the resources the output DTOs were built from, by reference type.
     *
     * @var array<int, \WeakMap<object, string|null>>
     */
    private array $iris = [];

    public function __construct(
        #[AutowireDecorated]
        private readonly IriConverterInterface $decorated,
        private readonly OutputMapperRegistry $outputMapperRegistry,
    ) {
    }

    public function getResourceFromIri(string $iri, array $context = [], ?Operation $operation = null): object
    {
        return $this->decorated->getResourceFromIri($iri, $context, $operation);
    }

    public function getIriFromResource(object|string $resource, int $referenceType = UrlGeneratorInterface::ABS_PATH, ?Operation $operation = null, array $context = []): ?string
    {
        if (\is_object($resource) && null !== $source = $this->outputMapperRegistry->getSource($resource)) {
            $iris = $this->iris[$referenceType] ??= new \WeakMap();

            return $iris[$source] ??= $this->decorated->getIriFromResource($source, $referenceType);
        }

        return $this->decorated->getIriFromResource($resource, $referenceType, $operation, $context);
    }
}
