<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use App\Api\Model\Output\AttributeVersionOutput;
use App\Attribute\Version\AttributeTextPatcher;
use App\Attribute\Version\AttributeVersionAccess;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeVersion;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: AttributeVersionOutput::class)]
final readonly class AttributeVersionOutputMapper implements OutputMapperInterface
{
    public function __construct(
        private AttributeTextPatcher $textPatcher,
        private AttributeVersionAccess $access,
    ) {
    }

    public function supports(object $data): bool
    {
        return $data instanceof AttributeVersion;
    }

    /**
     * @param AttributeVersion $data
     */
    public function map(object $data, array $context = []): object
    {
        $definition = $data->getDefinition();

        $output = new AttributeVersionOutput();
        $output->setId($data->getId());
        $output->assetId = $data->getAsset()->getId();
        $output->definitionId = $definition->getId();
        $output->definitionName = $definition->getName();
        $output->multiple = $definition->isMultiple();
        $output->locale = $data->getLocale();
        $output->removed = array_map(static fn (array $item): array => [
            ...$item,
            'origin' => Attribute::ORIGIN_LABELS[$item['origin'] ?? Attribute::ORIGIN_MACHINE] ?? null,
        ], $data->getRemoved());
        $output->added = $data->getAdded();
        $output->textDiff = null !== $data->getPatch() ? $this->textPatcher->toHunks($data->getPatch()) : null;
        $output->createdAt = $data->getCreatedAt();
        $output->operationId = $data->getOperationId();
        $output->actorType = $data->getActorType()->getKey();
        $output->userId = $data->getUserId();
        $output->userName = $data->getUserName();
        $output->clientId = $data->getClientId();
        $output->restorable = $this->access->canEdit($definition);

        return $output;
    }
}
