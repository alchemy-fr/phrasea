<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\BatchAttributeManager;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the proposals of the model as machine values, according to the overwrite policy.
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

    public function __construct(
        private EntityManagerInterface $em,
        private BatchAttributeManager $batchAttributeManager,
    ) {
    }

    /**
     * @param DescriptionProposal[] $proposals
     *
     * @return array<string, mixed> the values written, by target key (a list for a multi-valued attribute)
     */
    public function write(Asset $asset, string $overwrite, string $vendorContext, array $proposals): array
    {
        $existing = $this->getExistingValues($asset, $proposals);

        $input = new AssetAttributeBatchUpdateInput();
        $written = [];
        foreach ($proposals as $proposal) {
            $target = $proposal->target;
            if ([] === $proposal->values) {
                continue;
            }

            $current = $existing[$target->definition->getId()][self::getLocaleKey($target->locale)] ?? [];
            if (!self::canReplace($current, $overwrite)) {
                continue;
            }

            if ([] !== $current) {
                $delete = $this->createAction($target, BatchAttributeManager::ACTION_DELETE, $vendorContext);
                $delete->ids = array_map(static fn (Attribute $attribute): string => $attribute->getId(), $current);
                $input->actions[] = $delete;
            }

            if ($target->isMultiple()) {
                foreach ($proposal->values as $position => $value) {
                    $add = $this->createAction($target, BatchAttributeManager::ACTION_ADD, $vendorContext);
                    $add->value = $value;
                    $add->position = $position;
                    $input->actions[] = $add;
                }
                $written[$target->key] = $proposal->displayValues;
            } else {
                $set = $this->createAction($target, BatchAttributeManager::ACTION_SET, $vendorContext);
                $set->value = $proposal->values[0];
                $input->actions[] = $set;
                $written[$target->key] = $proposal->displayValues[0] ?? $proposal->values[0];
            }
        }

        if ([] !== $input->actions) {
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
     * @param Attribute[] $current the values of the attribute in the locale of the target
     */
    private static function canReplace(array $current, string $overwrite): bool
    {
        return match ($overwrite) {
            self::OVERWRITE_ALL => true,
            self::OVERWRITE_EMPTY => [] === $current,
            default => [] === array_filter($current, static fn (Attribute $attribute): bool => Attribute::ORIGIN_MACHINE !== $attribute->getOrigin()
                || AiDescriberIntegration::NAME !== $attribute->getOriginVendor()),
        };
    }

    private function createAction(DescriptionTarget $target, string $action, string $vendorContext): AttributeActionInput
    {
        $i = new AttributeActionInput();
        $i->action = $action;
        $i->definitionId = $target->definition->getId();
        // A deletion targets the IDs it is given: an origin would filter them further
        if (BatchAttributeManager::ACTION_DELETE !== $action) {
            $i->locale = $target->locale;
            $i->origin = Attribute::ORIGIN_LABELS[Attribute::ORIGIN_MACHINE];
            $i->originVendor = AiDescriberIntegration::NAME;
            $i->originVendorContext = $vendorContext;
        }

        return $i;
    }

    /**
     * The values of the asset itself (its ID is known), by definition and locale.
     *
     * @param DescriptionProposal[] $proposals
     *
     * @return array<string, array<string, Attribute[]>>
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
            $existing[$definition->getId()][self::getLocaleKey($locale)][] = $attribute;
        }

        return $existing;
    }

    private static function getLocaleKey(?string $locale): string
    {
        return null !== $locale && '' !== $locale ? LocaleUtil::normalizeLocale($locale) : '';
    }
}
