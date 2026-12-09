<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\RenditionFactory\BuildConfigDocumentation;
use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\Transformer\FamilyAwareModuleInterface;
use Alchemy\RenditionFactory\Transformer\GeneratorModuleInterface;
use Alchemy\RenditionFactory\Transformer\TransformerModuleInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Documentation\ConfigurationReferenceDumper;
use App\Model\RenditionBuildReference;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * @implements ProviderInterface<RenditionBuildReference>
 */
final readonly class RenditionBuildReferenceProvider implements ProviderInterface
{
    /**
     * @param ServiceLocator<TransformerModuleInterface> $transformers
     * @param ServiceLocator<GeneratorModuleInterface>   $generators
     */
    public function __construct(
        #[AutowireLocator(TransformerModuleInterface::TAG)]
        private ServiceLocator $transformers,
        #[AutowireLocator(GeneratorModuleInterface::TAG)]
        private ServiceLocator $generators,
        private BuildConfigDocumentation $buildConfigDocumentation,
        private ConfigurationReferenceDumper $referenceDumper,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object
    {
        $object = new RenditionBuildReference();
        $object->reference = $this->referenceDumper->dumpTree($this->buildConfigDocumentation->getTreeBuilder());

        foreach ([$this->transformers, $this->generators] as $modules) {
            foreach (array_keys($modules->getProvidedServices()) as $name) {
                /** @var TransformerModuleInterface|GeneratorModuleInterface $module */
                $module = $modules->get($name);
                $documentation = $module->getDocumentation();

                $description = trim($documentation->getHeader());
                if ($module instanceof FamilyAwareModuleInterface && null !== $families = $module::getSupportedInputFamilies()) {
                    $description = trim($description."\n".sprintf('Input families: %s.', implode(', ', array_map(fn (FamilyEnum $family): string => $family->value, $families))));
                }

                $object->references[] = [
                    'name' => $name,
                    'description' => $description ?: null,
                    'reference' => $this->referenceDumper->dumpDocumentation($documentation),
                ];
            }
        }

        return $object;
    }
}
