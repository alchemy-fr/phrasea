<?php

declare(strict_types=1);

namespace App\Attribute;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Api\Model\Input\Attribute\AbstractBaseAttributeInput;
use App\Api\Model\Input\Attribute\AbstractExtendedAttributeInput;
use App\Api\Model\Input\Attribute\AttributeInput;
use App\Entity\Core\AbstractBaseAttribute;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Repository\Core\AttributeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class AttributeAssigner
{
    public function __construct(
        private AttributeTypeRegistry $attributeTypeRegistry,
        private AttributeRepository $attributeRepository,
        private EntityManagerInterface $em,
        private AttributeValueChecker $valueChecker,
    ) {
    }

    public function resetAssetAttributesCache(Asset $asset): void
    {
        $this->attributeRepository->resetAssetCache($asset);
    }

    public function normalizeValue(AttributeDefinition $definition, mixed $value): mixed
    {
        $type = $this->attributeTypeRegistry->getStrictType($definition->getType());

        return $type->normalizeValue($value);
    }

    public function assignAttributeFromInput(AbstractBaseAttribute $attribute, AbstractBaseAttributeInput $data, mixed $normalizedValue): void
    {
        if (null === $normalizedValue) {
            throw new \LogicException('NULL value should never be passed here');
        }

        if ($data instanceof AbstractExtendedAttributeInput) {
            assert($attribute instanceof Attribute);
            if ($data->origin) {
                if (false !== $k = array_search($data->origin, Attribute::ORIGIN_LABELS, true)) {
                    $attribute->setOrigin($k);
                } else {
                    throw new BadRequestHttpException(sprintf('Invalid origin value "%s", allowed ones are: %s', $data->origin, implode(', ', Attribute::ORIGIN_LABELS)));
                }
            } elseif (!$attribute->hasOrigin()) {
                $attribute->setOrigin(Attribute::ORIGIN_MACHINE);
            }

            if ($data->status) {
                $attribute->setStatus(self::getStatus($data->status));
            } elseif (Attribute::ORIGIN_HUMAN === $attribute->getOrigin()) {
                // A value written by a user is a value of the asset, not a suggestion
                $attribute->setStatus(Attribute::STATUS_VALID);
            }
            // Editing an existing value only changes what the input provides (merge patch semantics)
            $isNew = null === $attribute->getCreatedAt();
            if ($isNew || null !== $data->originUserId) {
                $attribute->setOriginUserId($data->originUserId);
            }
            if ($isNew || null !== $data->originVendor) {
                $attribute->setOriginVendor($data->originVendor);
            }
            if ($isNew || null !== $data->originVendorContext) {
                $attribute->setOriginVendorContext($data->originVendorContext);
            }
            if ($data->confidence) {
                $attribute->setConfidence($data->confidence);
            }
            if (null !== $data->annotations) {
                $attribute->setAssetAnnotations($data->annotations ?: null);
            }
            if (null !== $data->embedding) {
                $attribute->setEmbedding($data->embedding);
            }
        }

        if ($data->locale) {
            // A locale on a non-translatable definition would hide the value from every read
            $attribute->setLocale($attribute->getDefinition()->isTranslatable()
                ? LocaleUtil::normalizeLocale($data->locale)
                : null
            );
        }

        $type = $this->attributeTypeRegistry->getStrictType($attribute->getDefinition()->getType());
        $value = $type->convertToDbValue($normalizedValue);

        if (null === $value) {
            throw new InvalidAttributeValueException(sprintf('Normalized "%s" value is NULL (from: "%s"): %s', $type::getName(), get_debug_type($normalizedValue), var_export($normalizedValue, true)));
        }

        $attribute->setValue($value);
        $attribute->setInvalid(null !== $this->valueChecker->getErrors($attribute->getDefinition(), $normalizedValue));
        $attribute->setPosition($data->position ?? 0);
    }

    /**
     * @param string $status a label of Attribute::STATUS_LABELS
     */
    public static function getStatus(string $status): int
    {
        if (false !== $k = array_search($status, Attribute::STATUS_LABELS, true)) {
            return $k;
        }

        throw new BadRequestHttpException(sprintf('Invalid status value "%s", allowed ones are: %s', $status, implode(', ', Attribute::STATUS_LABELS)));
    }

    public function upsertOrRemoveAttribute(
        AttributeDefinition $attributeDefinition,
        Asset $asset,
        AttributeInput $data,
        bool $persist = true,
    ): ?Attribute {
        $normalizedValue = $this->normalizeValue($attributeDefinition, $data->value);
        $locale = $data->locale ? LocaleUtil::normalizeLocale($data->locale) : null;
        if (null === $normalizedValue) {
            if ($persist && (null !== $attribute = $this->getAttribute($attributeDefinition, $asset, $locale))) {
                $this->em->remove($attribute);
            }

            $this->resetAssetAttributesCache($asset);

            return null;
        }

        $attribute = $this->getOrCreateAttribute($attributeDefinition, $asset, $locale);

        $this->assignAttributeFromInput($attribute, $data, $normalizedValue);
        if ($persist) {
            $this->em->persist($attribute);
        }

        $this->resetAssetAttributesCache($attribute->getAsset());

        return $attribute;
    }

    private function getOrCreateAttribute(AttributeDefinition $attributeDefinition, Asset $asset, ?string $locale): Attribute
    {
        $attribute = $this->getAttribute($attributeDefinition, $asset, $locale);
        if ($attribute instanceof Attribute) {
            return $attribute;
        }

        $attribute = new Attribute();
        $attribute->setDefinition($attributeDefinition);
        $attribute->setAsset($asset);
        $asset->addAttribute($attribute);

        return $attribute;
    }

    /**
     * The value of the asset in the locale: its suggestions are left untouched.
     */
    private function getAttribute(AttributeDefinition $attributeDefinition, Asset $asset, ?string $locale): ?Attribute
    {
        if ($attributeDefinition->isMultiple()) {
            throw new \LogicException('Multiple attributes are not supported');
        }

        $criteria = [
            'definition' => $attributeDefinition->getId(),
            'asset' => $asset->getId(),
            'status' => Attribute::STATUS_VALID,
        ];
        if ($attributeDefinition->isTranslatable()) {
            $criteria['locale'] = $locale;
        }

        return $this->attributeRepository->findOneBy($criteria);
    }
}
