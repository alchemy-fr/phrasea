<?php

declare(strict_types=1);

namespace App\Attribute;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\CoreBundle\Util\LocaleUtil;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\Model\Input\Attribute\AbstractBaseAttributeInput;
use App\Api\Model\Input\Attribute\AbstractExtendedAttributeInput;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Model\AssetTypeEnum;
use App\Repository\Core\AttributeDefinitionRepository;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Checks the number of values of the multiple attributes against the bounds of their definition
 * ("minEntries", "maxEntries").
 *
 * Only the values of the asset count (not its suggestions), per locale. With a minimum, at least one locale
 * is filled and every filled locale reaches the minimum. A definition allowing invalid values is never checked.
 *
 * @phpstan-import-type EntryRow from BatchEntriesSimulator
 * @phpstan-import-type EntryRows from BatchEntriesSimulator
 */
final readonly class AttributeEntriesValidator
{
    public function __construct(
        private EntityManagerInterface $em,
        private AttributeDefinitionRepository $definitionRepository,
        private AttributeTypeRegistry $typeRegistry,
        private BatchEntriesSimulator $simulator,
        private Security $security,
    ) {
    }

    /**
     * The values given to a new asset, and the mandatory attributes it is given no value for.
     *
     * @param iterable<AbstractBaseAttributeInput> $inputs
     */
    public function validateNewAsset(string $workspaceId, bool $isStory, iterable $inputs): void
    {
        $target = $isStory ? AssetTypeEnum::Story : AssetTypeEnum::Asset;
        [$definitions, $counts] = $this->countInputs($workspaceId, $inputs);

        $messages = [];
        foreach ($this->definitionRepository->getWorkspaceMultipleDefinitions($workspaceId) as $definition) {
            if (!isset($definitions[$definition->getId()]) && ($definition->getMinEntries() ?? 0) > 0) {
                $definitions[$definition->getId()] = $definition;
            }
        }

        foreach ($definitions as $id => $definition) {
            $definitionCounts = $counts[$id] ?? [];
            // Not filled: only refused when the user could have filled it and nothing else does
            $checkMin = [] !== $definitionCounts || $this->isRequiredAtCreation($definition, $target);
            array_push($messages, ...self::getCountErrors($definition, $definitionCounts, $checkMin));
        }

        self::throwViolations($messages, 'attributes');
    }

    /**
     * The values of an asset data template, which is partial: only the maximum applies.
     *
     * @param iterable<AbstractBaseAttributeInput> $inputs
     */
    public function validateTemplate(string $workspaceId, iterable $inputs): void
    {
        [$definitions, $counts] = $this->countInputs($workspaceId, $inputs);

        $messages = [];
        foreach ($definitions as $id => $definition) {
            array_push($messages, ...self::getCountErrors($definition, $counts[$id] ?? [], checkMin: false));
        }

        self::throwViolations($messages, 'attributes');
    }

    /**
     * The values the assets would end with after a batch update, for the attributes it touches.
     *
     * @param array<string, Asset> $assets          every asset of the batch, by ID
     * @param string[]             $defaultAssetIds the assets of the actions that name none
     *
     * @return array<string, list<string>> the errors by asset ID
     */
    public function getBatchErrors(string $workspaceId, array $assets, array $defaultAssetIds, AssetAttributeBatchUpdateInput $input): array
    {
        [$definitions, $rows, $touched] = $this->simulateBatch($workspaceId, $assets, $defaultAssetIds, $input);

        $errors = [];
        foreach ($touched as $assetId => $definitionIds) {
            $asset = $assets[$assetId] ?? null;
            foreach (array_keys($definitionIds) as $definitionId) {
                $definition = $definitions[$definitionId];
                if (null === $asset || !$definition->isTargetedForAsset($asset)) {
                    continue;
                }

                $messages = self::getCountErrors($definition, BatchEntriesSimulator::countByLocale($rows[$assetId][$definitionId] ?? []));
                if ([] !== $messages) {
                    $errors[$assetId] = [...($errors[$assetId] ?? []), ...$messages];
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, Asset> $assets
     * @param string[]             $defaultAssetIds
     *
     * @return array{0: array<string, AttributeDefinition>, 1: EntryRows, 2: array<string, array<string, true>>} the bounded definitions of the batch by ID, the values the assets would end with, and the definitions touched by asset ID
     */
    public function simulateBatch(string $workspaceId, array $assets, array $defaultAssetIds, AssetAttributeBatchUpdateInput $input): array
    {
        $definitions = [];
        $actions = [];
        foreach ($input->actions as $action) {
            $definition = $this->getActionDefinition($workspaceId, $action);
            if (null !== $definition && self::isBounded($definition)) {
                $definitions[$definition->getId()] = $definition;
                $actions[] = [$action, $definition];
            }
        }
        if ([] === $actions || [] === $assets) {
            return [$definitions, [], []];
        }

        [$rows, $touched] = $this->simulator->simulate(
            $this->loadRows(array_keys($assets), array_keys($definitions)),
            $actions,
            $assets,
            $defaultAssetIds,
        );

        return [$definitions, $rows, $touched];
    }

    /**
     * Accepting suggestions adds them to the values of the asset: never beyond the maximum.
     * The minimum is not checked, the suggestions being accepted one by one.
     *
     * @param Attribute[] $suggestions
     */
    public function validateAcceptedSuggestions(array $suggestions): void
    {
        $definitions = [];
        $assetIds = [];
        foreach ($suggestions as $suggestion) {
            $definition = $suggestion->getDefinition();
            if (null !== $definition && self::isBounded($definition) && null !== $definition->getMaxEntries()) {
                $definitions[$definition->getId()] = $definition;
                $assetIds[$suggestion->getAsset()->getId()] = true;
            }
        }
        if ([] === $definitions) {
            return;
        }

        $rows = $this->loadRows(array_keys($assetIds), array_keys($definitions));
        $touched = [];
        foreach ($suggestions as $suggestion) {
            $definitionId = $suggestion->getDefinition()?->getId();
            if (!isset($definitions[$definitionId])) {
                continue;
            }

            $assetId = $suggestion->getAsset()->getId();
            $locale = self::getLocaleKey($definitions[$definitionId], $suggestion->getLocale());
            foreach ($rows[$assetId][$definitionId] ?? [] as $row) {
                // Accepting a value the asset already has adds nothing
                if (Attribute::STATUS_VALID === $row['status'] && $row['value'] === $suggestion->getValue() && self::getLocaleKey($definitions[$definitionId], $row['locale']) === $locale) {
                    continue 2;
                }
            }
            $rows[$assetId][$definitionId][] = [
                'id' => $suggestion->getId(),
                'locale' => '' !== $locale ? $locale : null,
                'value' => $suggestion->getValue(),
                'origin' => $suggestion->getOrigin(),
                'originVendor' => $suggestion->getOriginVendor(),
                'originVendorContext' => $suggestion->getOriginVendorContext(),
                'status' => Attribute::STATUS_VALID,
            ];
            $touched[$assetId][$definitionId] = true;
        }

        $messages = [];
        foreach ($touched as $assetId => $definitionIds) {
            foreach (array_keys($definitionIds) as $definitionId) {
                array_push($messages, ...self::getCountErrors(
                    $definitions[$definitionId],
                    BatchEntriesSimulator::countByLocale($rows[$assetId][$definitionId]),
                    checkMin: false,
                ));
            }
        }

        self::throwViolations(array_values(array_unique($messages)), 'ids');
    }

    /**
     * A value added to the asset on its own: only the maximum applies, otherwise nothing could be started.
     *
     * @return list<string>
     */
    public function getAddedValueErrors(Attribute $attribute): array
    {
        $definition = $attribute->getDefinition();
        $asset = $attribute->getAsset();
        if (null === $definition || null === $asset || !self::isBounded($definition) || Attribute::STATUS_VALID !== $attribute->getStatus()) {
            return [];
        }

        $rows = array_filter(
            $this->loadRows([$asset->getId()], [$definition->getId()])[$asset->getId()][$definition->getId()] ?? [],
            static fn (array $row): bool => $row['id'] !== $attribute->getId(),
        );
        $rows[] = self::toRow($attribute, $definition);

        return self::getCountErrors($definition, BatchEntriesSimulator::countByLocale(array_values($rows)), checkMin: false);
    }

    /**
     * A value removed from the asset on its own: only the minimum applies.
     *
     * @return list<string>
     */
    public function getRemovedValueErrors(Attribute $attribute): array
    {
        $definition = $attribute->getDefinition();
        $asset = $attribute->getAsset();
        if (null === $definition || null === $asset || !self::isBounded($definition) || Attribute::STATUS_VALID !== $attribute->getStatus()) {
            return [];
        }

        $rows = array_filter(
            $this->loadRows([$asset->getId()], [$definition->getId()])[$asset->getId()][$definition->getId()] ?? [],
            static fn (array $row): bool => $row['id'] !== $attribute->getId(),
        );

        return self::getCountErrors($definition, BatchEntriesSimulator::countByLocale(array_values($rows)), checkMax: false);
    }

    /**
     * @param array<string, int> $counts the number of values by locale ("" without locale)
     *
     * @return list<string>
     */
    public static function getCountErrors(AttributeDefinition $definition, array $counts, bool $checkMin = true, bool $checkMax = true): array
    {
        return self::isBounded($definition) ? self::getBoundsErrors($definition, $counts, $checkMin, $checkMax) : [];
    }

    /**
     * Same as getCountErrors(), whether the definition refuses the values out of its limits or not.
     *
     * @param array<string, int> $counts the number of values by locale ("" without locale)
     *
     * @return list<string>
     */
    public static function getBoundsErrors(AttributeDefinition $definition, array $counts, bool $checkMin = true, bool $checkMax = true): array
    {
        if (!$definition->hasEntriesLimits()) {
            return [];
        }

        $counts = array_filter($counts, static fn (int $count): bool => $count > 0);
        $name = (string) $definition->getName();
        $errors = [];

        $max = $definition->getMaxEntries();
        if ($checkMax && null !== $max) {
            foreach ($counts as $locale => $count) {
                if ($count > $max) {
                    $errors[] = sprintf('Attribute "%s"%s accepts %s at most', $name, self::formatLocale($locale), self::formatValues($max));
                }
            }
        }

        $min = $definition->getMinEntries() ?? 0;
        if ($checkMin && $min > 0) {
            if ([] === $counts) {
                $errors[] = sprintf('Attribute "%s" is required: it needs at least %s', $name, self::formatValues($min));
            }
            foreach ($counts as $locale => $count) {
                if ($count < $min) {
                    $errors[] = sprintf('Attribute "%s"%s needs at least %s', $name, self::formatLocale($locale), self::formatValues($min));
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, list<string>> $errors the errors by asset ID
     */
    public static function createBatchException(array $errors, string $propertyPath): ValidationException
    {
        $assetCounts = [];
        foreach ($errors as $messages) {
            foreach (array_unique($messages) as $message) {
                $assetCounts[$message] = ($assetCounts[$message] ?? 0) + 1;
            }
        }

        $violations = new ConstraintViolationList();
        foreach ($assetCounts as $message => $count) {
            $message = sprintf('%s (%d %s)', $message, $count, 1 === $count ? 'asset' : 'assets');
            $violations->add(new ConstraintViolation($message, null, [], null, $propertyPath, null));
        }

        return new ValidationException($violations);
    }

    /**
     * @param list<string> $messages
     */
    public static function throwViolations(array $messages, string $propertyPath): void
    {
        if ([] === $messages) {
            return;
        }

        $violations = new ConstraintViolationList();
        foreach ($messages as $message) {
            $violations->add(new ConstraintViolation($message, null, [], null, $propertyPath, null));
        }

        throw new ValidationException($violations);
    }

    private static function isBounded(AttributeDefinition $definition): bool
    {
        return $definition->hasEntriesLimits() && !$definition->isAllowInvalid();
    }

    /**
     * Whether a new asset must be given values: not when the user cannot fill the attribute, nor when it fills itself.
     */
    private function isRequiredAtCreation(AttributeDefinition $definition, AssetTypeEnum $target): bool
    {
        if (!$definition->isEnabled()
            || !$definition->isEditable()
            || !$definition->isEditableInGui()
            || !$definition->isForTarget($target)
            || !empty($definition->getInitialValues())
            || !empty($definition->getReadFromMetadata())
        ) {
            return false;
        }

        $policy = $definition->getPolicy();

        return null !== $policy && ($policy->isEditable() || $this->security->isGranted(PermissionInterface::EDIT, $policy));
    }

    /**
     * @param iterable<AbstractBaseAttributeInput> $inputs
     *
     * @return array{0: array<string, AttributeDefinition>, 1: array<string, array<string, int>>} the bounded definitions given a value by ID, and their number of values by locale
     */
    private function countInputs(string $workspaceId, iterable $inputs): array
    {
        $definitions = [];
        $counts = [];
        foreach ($inputs as $input) {
            $definition = $this->getInputDefinition($workspaceId, $input);
            if (null === $definition || !self::isBounded($definition) || null === $input->value) {
                continue;
            }
            if ($input instanceof AbstractExtendedAttributeInput
                && $input->status
                && Attribute::STATUS_LABELS[Attribute::STATUS_VALID] !== $input->status
            ) {
                continue;
            }

            $id = $definition->getId();
            $definitions[$id] = $definition;
            $counts[$id] ??= [];
            $type = $this->typeRegistry->getStrictType((string) $definition->getType());
            $locale = self::getLocaleKey($definition, $input->locale);
            foreach (\is_array($input->value) ? $input->value : [$input->value] as $value) {
                if (null !== $value && null !== $type->normalizeValue($value)) {
                    $counts[$id][$locale] = ($counts[$id][$locale] ?? 0) + 1;
                }
            }
        }

        return [$definitions, $counts];
    }

    private function getInputDefinition(string $workspaceId, AbstractBaseAttributeInput $input): ?AttributeDefinition
    {
        $definition = $input->definition;
        if (null === $definition && $input->definitionId) {
            $definition = $this->definitionRepository->find($input->definitionId);
        } elseif (null === $definition && $input->name) {
            $definition = $this->definitionRepository->getAttributeDefinitionBySlug($workspaceId, $input->name);
        }

        return $definition instanceof AttributeDefinition && $definition->getWorkspaceId() === $workspaceId ? $definition : null;
    }

    /**
     * The definition BatchAttributeManager::handleBatch() writes for the action.
     */
    private function getActionDefinition(string $workspaceId, AttributeActionInput $action): ?AttributeDefinition
    {
        if (BatchAttributeManager::ACTION_SET === $action->action && $action->id) {
            try {
                $attribute = $this->em->find(Attribute::class, $action->id);
            } catch (ConversionException) {
                return null;
            }

            return $attribute instanceof Attribute ? $attribute->getDefinition() : null;
        }

        return $this->getInputDefinition($workspaceId, $action);
    }

    /**
     * @param string[] $assetIds
     * @param string[] $definitionIds
     *
     * @return EntryRows
     */
    private function loadRows(array $assetIds, array $definitionIds): array
    {
        $result = $this->em->createQueryBuilder()
            ->select('a.id, IDENTITY(a.asset) AS assetId, IDENTITY(a.definition) AS definitionId, a.locale, a.value, a.origin, a.originVendor, a.originVendorContext, a.status')
            ->from(Attribute::class, 'a')
            ->andWhere('a.asset IN (:assets)')
            ->andWhere('a.definition IN (:definitions)')
            ->setParameter('assets', $assetIds)
            ->setParameter('definitions', $definitionIds)
            ->addOrderBy('a.position', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $rows = [];
        foreach ($result as $row) {
            $rows[(string) $row['assetId']][(string) $row['definitionId']][] = [
                'id' => (string) $row['id'],
                'locale' => $row['locale'],
                'value' => $row['value'],
                'origin' => null !== $row['origin'] ? (int) $row['origin'] : null,
                'originVendor' => $row['originVendor'],
                'originVendorContext' => $row['originVendorContext'],
                'status' => (int) $row['status'],
            ];
        }

        return $rows;
    }

    /**
     * @return EntryRow
     */
    private static function toRow(Attribute $attribute, AttributeDefinition $definition): array
    {
        $locale = self::getLocaleKey($definition, $attribute->getLocale());

        return [
            'id' => $attribute->getId(),
            'locale' => '' !== $locale ? $locale : null,
            'value' => $attribute->getValue(),
            'origin' => $attribute->getOrigin(),
            'originVendor' => $attribute->getOriginVendor(),
            'originVendorContext' => $attribute->getOriginVendorContext(),
            'status' => $attribute->getStatus(),
        ];
    }

    private static function getLocaleKey(AttributeDefinition $definition, ?string $locale): string
    {
        if (!$definition->isTranslatable() || null === $locale || '' === $locale || AttributeInterface::NO_LOCALE === $locale) {
            return '';
        }

        return LocaleUtil::normalizeLocale($locale);
    }

    private static function formatLocale(string $locale): string
    {
        return '' !== $locale ? sprintf(' (%s)', $locale) : '';
    }

    private static function formatValues(int $count): string
    {
        return sprintf('%d %s', $count, 1 === $count ? 'value' : 'values');
    }
}
