<?php

declare(strict_types=1);

namespace App\OperationTask\Task;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Entity\Core\AttributeDefinition;
use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Service\Asset\Attribute\AttributeValuesCopier;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Copies the values of an attribute definition to another one of the same workspace and of the
 * same nature (e.g. its duplicate), for the assets having no value yet on the latter.
 */
#[AsTaggedItem(index: self::NAME)]
final readonly class CopyAttributeValuesTask implements OperationTaskInterface
{
    public const string NAME = 'copy_attribute_values';

    public function __construct(
        private AttributeDefinitionRepository $attributeDefinitionRepository,
        private AttributeValuesCopier $copier,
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
        foreach (['sourceDefinitionId', 'targetDefinitionId'] as $key) {
            if (empty($payload[$key] ?? null)) {
                throw new BadRequestHttpException(sprintf('%s is required', $key));
            }
        }
        if ($payload['sourceDefinitionId'] === $payload['targetDefinitionId']) {
            throw new BadRequestHttpException('sourceDefinitionId and targetDefinitionId must be different');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, RunContext $context): void
    {
        $source = DoctrineUtil::findStrictByRepo($this->attributeDefinitionRepository, $payload['sourceDefinitionId']);
        $target = DoctrineUtil::findStrictByRepo($this->attributeDefinitionRepository, $payload['targetDefinitionId']);
        $this->assertCompatible($source, $target);

        $this->copier->copy($source, $target, $context);
    }

    private function assertCompatible(AttributeDefinition $source, AttributeDefinition $target): void
    {
        foreach ([
            'workspace' => $source->getWorkspaceId() === $target->getWorkspaceId(),
            'type' => $source->getType() === $target->getType(),
            'entity list' => $source->getEntityList()?->getId() === $target->getEntityList()?->getId(),
            '"multiple" option' => $source->isMultiple() === $target->isMultiple(),
            '"translatable" option' => $source->isTranslatable() === $target->isTranslatable(),
        ] as $label => $same) {
            if (!$same) {
                throw new \InvalidArgumentException(sprintf('Cannot copy the values: the attribute definitions do not have the same %s', $label));
            }
        }
    }
}
