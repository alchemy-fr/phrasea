<?php

declare(strict_types=1);

namespace App\OperationTask\Task;

use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Service\Asset\Attribute\AttributeDefinitionOperationRunner;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Materialize an AttributeDefinition's fallback value into a stored Attribute for every
 * asset of its workspace that has no value yet for that definition.
 */
#[AsTaggedItem(index: self::NAME)]
final readonly class StoreFallbackAttributesTask implements OperationTaskInterface
{
    public const string NAME = 'store_fallback_attributes';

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
            AttributeDefinitionOperationRunner::OP_STORE_FALLBACK,
            $payload['definitionId'],
            $context,
        );
    }
}
