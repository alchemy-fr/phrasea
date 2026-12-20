<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\AttributeTypeRegistry;
use App\Attribute\BatchAttributeManager;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the proposals of the model as machine values, according to the overwrite policy:
 * as suggestions waiting for a review, or directly as values of the asset.
 */
final readonly class DescriptionWriter
{
    /** Fills the empty values and replaces the ones previously written by the integration */
    final public const string OVERWRITE_MACHINE = 'machine';
    /** Only fills the empty values */
    final public const string OVERWRITE_EMPTY = 'empty';
    /** Replaces any value, a human one included */
    final public const string OVERWRITE_ALL = 'all';

    final public const array OVERWRITE_POLICIES = [
        self::OVERWRITE_MACHINE,
        self::OVERWRITE_EMPTY,
        self::OVERWRITE_ALL,
    ];

    /** The proposals are suggestions, values of the asset once accepted by an editor */
    final public const string APPLY_REVIEW = 'review';
    /** The proposals are written as values of the asset */
    final public const string APPLY_DIRECT = 'direct';

    final public const array APPLY_MODES = [
        self::APPLY_REVIEW,
        self::APPLY_DIRECT,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private BatchAttributeManager $batchAttributeManager,
        private AttributeTypeRegistry $attributeTypeRegistry,
    ) {
    }

    /**
     * @param DescriptionProposal[] $proposals
     * @param string                $vendor    the integration writing the values, their origin vendor
     *
     * @return array<string, mixed> the values written, by target key (a list for a multi-valued attribute, an empty one or null once cleared)
     */
    public function write(Asset $asset, string $overwrite, string $vendorContext, array $proposals, string $applyMode = self::APPLY_DIRECT, string $vendor = AiDescriberIntegration::NAME): array
    {
        $existing = $this->getExistingValues($asset, $proposals);

        $input = new AssetAttributeBatchUpdateInput();
        $written = [];
        foreach ($proposals as $proposal) {
            $target = $proposal->target;
            $clear = [] === $proposal->values;
            if ($clear && (!$proposal->clear || self::APPLY_REVIEW === $applyMode)) {
                continue;
            }

            $byStatus = $existing[$target->definition->getId()][self::getLocaleKey($target->locale)] ?? [];
            $current = $byStatus[Attribute::STATUS_VALID] ?? [];
            if (!self::canReplace($current, $overwrite, $vendor)) {
                continue;
            }

            if (self::APPLY_REVIEW === $applyMode) {
                $this->addSuggestions($input, $written, $proposal, $byStatus, $vendorContext, $vendor);
                continue;
            }

            if ([] !== $current) {
                $input->actions[] = self::createDeleteAction($target, $current);
            }

            if ($clear) {
                $written[$target->key] = $target->isMultiple() ? [] : null;
                continue;
            }

            if ($target->isMultiple()) {
                foreach ($proposal->values as $position => $value) {
                    $add = $this->createAction($target, BatchAttributeManager::ACTION_ADD, $vendorContext, $vendor);
                    $add->value = $value;
                    $add->position = $position;
                    $input->actions[] = $add;
                }
                $written[$target->key] = $proposal->displayValues;
            } else {
                $set = $this->createAction($target, BatchAttributeManager::ACTION_SET, $vendorContext, $vendor);
                $set->value = $proposal->values[0];
                $input->actions[] = $set;
                $written[$target->key] = $proposal->displayValues[0] ?? $proposal->values[0];
            }
        }

        if (!empty($input->actions)) {
            $this->batchAttributeManager->handleBatch(
                $asset->getWorkspaceId(),
                [$asset->getId()],
                $input,
                null,
            );
        }

        return $written;
    }

    /**
     * Replaces the suggestions previously made for the target, leaving the values of the asset
     * untouched; a value the asset has already, or a value declined before, is not suggested.
     *
     * @param array<string, mixed>    $written
     * @param array<int, Attribute[]> $byStatus the attributes of the target, by status
     */
    private function addSuggestions(AssetAttributeBatchUpdateInput $input, array &$written, DescriptionProposal $proposal, array $byStatus, string $vendorContext, string $vendor): void
    {
        $target = $proposal->target;

        $previous = array_values(array_filter(
            $byStatus[Attribute::STATUS_REVIEW_PENDING] ?? [],
            static fn (Attribute $attribute): bool => $vendor === $attribute->getOriginVendor(),
        ));
        if ([] !== $previous) {
            $input->actions[] = self::createDeleteAction($target, $previous);
        }

        $known = [];
        foreach ([...($byStatus[Attribute::STATUS_VALID] ?? []), ...($byStatus[Attribute::STATUS_DECLINED] ?? [])] as $attribute) {
            $known[self::normalizeForComparison((string) $attribute->getValue())] = true;
        }

        $values = $displayValues = [];
        foreach ($proposal->values as $i => $value) {
            $key = $this->getComparisonKey($target, $value);
            if (null === $key || isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $values[] = $value;
            $displayValues[] = $proposal->displayValues[$i] ?? $value;
        }
        if ([] === $values) {
            return;
        }

        if ($target->isMultiple()) {
            foreach ($values as $position => $value) {
                $add = $this->createAction($target, BatchAttributeManager::ACTION_ADD, $vendorContext, $vendor, Attribute::STATUS_REVIEW_PENDING);
                $add->value = $value;
                $add->position = $position;
                $input->actions[] = $add;
            }
            $written[$target->key] = $displayValues;
        } else {
            $set = $this->createAction($target, BatchAttributeManager::ACTION_SET, $vendorContext, $vendor, Attribute::STATUS_REVIEW_PENDING);
            $set->value = $values[0];
            $input->actions[] = $set;
            $written[$target->key] = $displayValues[0];
        }
    }

    /**
     * The value as stored, for comparison with the stored ones, null when it cannot be stored.
     */
    private function getComparisonKey(DescriptionTarget $target, string|int|float|bool $value): ?string
    {
        $type = $this->attributeTypeRegistry->getStrictType($target->getType());
        $normalized = $type->normalizeValue($value);
        $dbValue = null !== $normalized ? $type->convertToDbValue($normalized) : null;

        return null !== $dbValue ? self::normalizeForComparison($dbValue) : null;
    }

    /**
     * Case and spaces aside: "A cat " is the value "a cat".
     */
    private static function normalizeForComparison(string $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));
    }

    /**
     * @param Attribute[] $current the values of the attribute in the locale of the target
     */
    private static function canReplace(array $current, string $overwrite, string $vendor): bool
    {
        return match ($overwrite) {
            self::OVERWRITE_ALL => true,
            self::OVERWRITE_EMPTY => [] === $current,
            default => [] === array_filter($current, static fn (Attribute $attribute): bool => Attribute::ORIGIN_MACHINE !== $attribute->getOrigin()
                || $vendor !== $attribute->getOriginVendor()),
        };
    }

    /**
     * @param Attribute[] $attributes
     */
    private static function createDeleteAction(DescriptionTarget $target, array $attributes): AttributeActionInput
    {
        // A deletion targets the IDs it is given: an origin would filter them further
        $delete = new AttributeActionInput();
        $delete->action = BatchAttributeManager::ACTION_DELETE;
        $delete->definitionId = $target->definition->getId();
        $delete->ids = array_map(static fn (Attribute $attribute): string => $attribute->getId(), $attributes);

        return $delete;
    }

    private function createAction(DescriptionTarget $target, string $action, string $vendorContext, string $vendor, int $status = Attribute::STATUS_VALID): AttributeActionInput
    {
        $i = new AttributeActionInput();
        $i->action = $action;
        $i->definitionId = $target->definition->getId();
        $i->locale = $target->locale;
        $i->origin = Attribute::ORIGIN_LABELS[Attribute::ORIGIN_MACHINE];
        $i->originVendor = $vendor;
        $i->originVendorContext = $vendorContext;
        $i->status = Attribute::STATUS_LABELS[$status];

        return $i;
    }

    /**
     * The values and suggestions of the asset itself (its ID is known), by definition, locale and status.
     *
     * @param DescriptionProposal[] $proposals
     *
     * @return array<string, array<string, array<int, Attribute[]>>>
     */
    private function getExistingValues(Asset $asset, array $proposals): array
    {
        $definitionIds = array_values(array_unique(array_map(static fn (DescriptionProposal $p): string => $p->target->definition->getId(), $proposals)));
        if ([] === $definitionIds) {
            return [];
        }

        /** @var Attribute[] $attributes */
        $attributes = $this->em->getRepository(Attribute::class)->findBy([
            'asset' => $asset->getId(),
            'definition' => $definitionIds,
        ]);

        $existing = [];
        foreach ($attributes as $attribute) {
            $definition = $attribute->getDefinition();
            $locale = $definition->isTranslatable() ? $attribute->getLocale() : null;
            $existing[$definition->getId()][self::getLocaleKey($locale)][$attribute->getStatus()][] = $attribute;
        }

        return $existing;
    }

    private static function getLocaleKey(?string $locale): string
    {
        return null !== $locale && '' !== $locale ? LocaleUtil::normalizeLocale($locale) : '';
    }
}
