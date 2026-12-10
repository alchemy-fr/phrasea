<?php

declare(strict_types=1);

namespace App\OperationTask\Task;

use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Service\Asset\Attribute\AttributeDefinitionOperationRunner;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Recompute an AttributeDefinition's initial value (from its initialValues Twig templates
 * and/or readFromMetadata) for every asset of its workspace, overwriting the previously
 * stored attributes for that definition.
 */
#[AsTaggedItem(index: self::NAME)]
final readonly class RecomputeInitialValuesTask implements OperationTaskInterface
{
    public const string NAME = 'recompute_initial_values';

    public function __construct(
        private AttributeDefinitionOperationRunner $runner,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): void
    {
        if (empty($payload['definitionId'] ?? null)) {
            throw new BadRequestHttpException('definitionId is required');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, RunContext $context): void
    {
        $this->runner->run(
            AttributeDefinitionOperationRunner::OP_RECOMPUTE_INITIAL,
            $payload['definitionId'],
            $context,
        );
    }
}
