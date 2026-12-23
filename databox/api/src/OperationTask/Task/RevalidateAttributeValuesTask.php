<?php

declare(strict_types=1);

namespace App\OperationTask\Task;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Service\Asset\Attribute\AttributeValuesRevalidator;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Checks the values of an attribute definition against its type and its limits, after the limits changed:
 * the values out of them are flagged as invalid, the ones back within them no longer are.
 */
#[AsTaggedItem(index: self::NAME)]
final readonly class RevalidateAttributeValuesTask implements OperationTaskInterface
{
    public const string NAME = 'revalidate_attribute_values';

    public function __construct(
        private AttributeDefinitionRepository $attributeDefinitionRepository,
        private AttributeValuesRevalidator $revalidator,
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
        $definition = DoctrineUtil::findStrictByRepo($this->attributeDefinitionRepository, $payload['definitionId']);

        $this->revalidator->revalidate($definition, $context);
    }
}
