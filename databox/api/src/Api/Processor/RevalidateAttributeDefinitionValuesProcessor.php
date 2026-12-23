<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Core\AttributeDefinition;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\Task\RevalidateAttributeValuesTask;

/**
 * Starts the operation task checking the values of the assets against the limits of the definition.
 * Creating an operation task directly is left to the admins: the right to edit the definition is enough here.
 *
 * @implements ProcessorInterface<AttributeDefinition, AttributeDefinition>
 */
final class RevalidateAttributeDefinitionValuesProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly OperationTaskManager $taskManager,
    ) {
    }

    /**
     * @param AttributeDefinition $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AttributeDefinition
    {
        $data->valuesRevalidationTaskId = $this->taskManager->createTask($this->getStrictUserOrOAuthClient(), RevalidateAttributeValuesTask::NAME, [
            'definitionId' => $data->getId(),
        ])->getId();

        return $data;
    }
}
