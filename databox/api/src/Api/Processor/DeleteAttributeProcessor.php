<?php

declare(strict_types=1);

namespace App\Api\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Attribute\AttributeEntriesValidator;
use App\Entity\Core\Attribute;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Refuses to remove a value of a multiple attribute below the "minEntries" of its definition.
 *
 * @implements ProcessorInterface<Attribute, mixed>
 */
final readonly class DeleteAttributeProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $removeProcessor
     */
    public function __construct(
        private AttributeEntriesValidator $entriesValidator,
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private ProcessorInterface $removeProcessor,
    ) {
    }

    /**
     * @param Attribute $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        AttributeEntriesValidator::throwViolations($this->entriesValidator->getRemovedValueErrors($data), 'value');

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }
}
