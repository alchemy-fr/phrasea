<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\DateTimeAttributeType;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Elasticsearch\SimilarAssetSearch;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeEntity;
use App\Integration\Ai\AssetLlmInputBuilder;
use App\Integration\Ai\Llm\LlmImage;
use App\Repository\Core\AttributeEntityRepository;
use App\Service\Vector\AssetEmbeddingManager;
use App\Util\DateUtil;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The values validated by people (written by a user, or suggested and accepted) on the assets
 * visually close to the one described, given to the model as examples: a correction serves the
 * next analyses, without any training.
 */
class ExampleProvider
{
    final public const string SCOPE_PUBLIC = 'public';
    final public const string SCOPE_WORKSPACE = 'workspace';

    final public const array SCOPES = [
        self::SCOPE_PUBLIC,
        self::SCOPE_WORKSPACE,
    ];

    final public const int MAX_EXAMPLES = 10;
    final public const int MAX_IMAGES = 5;

    /**
     * Characters of the examples sent at most: the examples beyond are left out.
     */
    final public const int MAX_LENGTH = 10_000;

    /**
     * Characters of a text value sent at most.
     */
    final public const int MAX_VALUE_LENGTH = 500;

    /**
     * Nearest assets read, among which the examples are the ones having values.
     */
    private const int CANDIDATES = 50;

    public function __construct(
        private readonly AssetEmbeddingManager $assetEmbeddingManager,
        private readonly SimilarAssetSearch $similarAssetSearch,
        private readonly AttributeEntityRepository $attributeEntityRepository,
        private readonly AssetLlmInputBuilder $inputBuilder,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param DescriptionTarget[] $targets       the values asked for: the examples only give theirs
     * @param float               $minSimilarity cosine similarity of an example with the asset at least
     * @param string              $scope         see SCOPES: "public" only reads the assets every reader of the workspace sees
     *
     * @return DescriptionExample[] the nearest first
     */
    public function getExamples(Asset $asset, array $targets, int $limit, float $minSimilarity, string $scope): array
    {
        if ($limit <= 0 || [] === $targets) {
            return [];
        }

        $embedding = $this->assetEmbeddingManager->getAssetEmbedding($asset);
        if (null === $embedding) {
            $this->logger->info(sprintf('AI describer: asset "%s" has no embedding, it is described without example', $asset->getId()));

            return [];
        }

        $similarities = array_filter(
            $this->similarAssetSearch->findWorkspaceNeighbors($asset, $embedding, self::CANDIDATES, self::SCOPE_WORKSPACE !== $scope),
            static fn (float $similarity): bool => $similarity >= $minSimilarity,
        );
        if ([] === $similarities) {
            return [];
        }

        $valuesByAsset = $this->loadValues(array_keys($similarities), $targets);

        $examples = [];
        $signatures = [];
        foreach ($similarities as $assetId => $similarity) {
            $values = $valuesByAsset[$assetId] ?? [];
            if ([] === $values) {
                continue;
            }
            // A copy of an example already given teaches nothing more
            $signature = self::getSignature($values);
            if (isset($signatures[$signature])) {
                continue;
            }
            $signatures[$signature] = true;

            $examples[] = new DescriptionExample(count($examples) + 1, (string) $assetId, $similarity, $values);
            if (count($examples) >= $limit) {
                break;
            }
        }

        return $examples;
    }

    /**
     * The examples as sent with these targets, one JSON object per line, within MAX_LENGTH: the
     * terms labelled as the vocabulary of the target offers them.
     *
     * @param DescriptionExample[] $examples
     * @param DescriptionTarget[]  $targets
     *
     * @return array<int, string> the line of each example sent, by number
     */
    public function formatExamples(array $examples, array $targets): array
    {
        $lines = [];
        $length = 0;
        foreach ($examples as $example) {
            $values = [];
            foreach ($targets as $target) {
                $items = [];
                foreach ($example->values[$target->key] ?? [] as $value) {
                    if ($value instanceof AttributeEntity) {
                        $value = $target->vocabulary?->getOfferedLabel($value);
                        if (null === $value) {
                            continue;
                        }
                    }
                    $items[] = $value;
                }
                if ([] !== $items) {
                    $values[$target->key] = $target->isMultiple() ? $items : $items[0];
                }
            }
            if ([] === $values) {
                continue;
            }

            $line = json_encode([
                'example' => $example->number,
                'similarity' => round($example->similarity, 2),
                'values' => $values,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $length += mb_strlen($line) + 1;
            if ($length > self::MAX_LENGTH) {
                break;
            }
            $lines[$example->number] = $line;
        }

        return $lines;
    }

    /**
     * The images of the first examples, each one labelled with its number.
     *
     * @param DescriptionExample[] $examples
     *
     * @return LlmImage[]
     */
    public function getImages(array $examples, int $limit, ?string $rendition, int $maxBytes): array
    {
        $images = [];
        foreach ($examples as $example) {
            if (count($images) >= $limit) {
                break;
            }
            $asset = $this->em->find(Asset::class, $example->assetId);
            if (!$asset instanceof Asset) {
                continue;
            }
            $image = $this->inputBuilder->getImage($asset, $rendition, $maxBytes, self::getImageLabel($example));
            if (null === $image) {
                $this->logger->info(sprintf('AI describer: the example asset "%s" has no image to send', $asset->getId()));
                continue;
            }
            $images[] = $image;
        }

        return $images;
    }

    public static function getImageLabel(DescriptionExample $example): string
    {
        return sprintf('Example %d', $example->number);
    }

    /**
     * The validated values of the targets, by asset and by target key.
     *
     * @param string[]            $assetIds the IDs of assets found in Elasticsearch, whose rights were applied there
     * @param DescriptionTarget[] $targets
     *
     * @return array<string, array<string, list<string|int|float|bool|AttributeEntity>>>
     */
    private function loadValues(array $assetIds, array $targets): array
    {
        $targetsByDefinition = [];
        foreach ($targets as $target) {
            $targetsByDefinition[$target->definition->getId()][] = $target;
        }

        // The condition on the origin is the one of Attribute::isValidated()
        /** @var Attribute[] $attributes */
        $attributes = $this->em->createQueryBuilder()
            ->select('a')
            ->from(Attribute::class, 'a')
            ->andWhere('a.asset IN (:assets)')
            ->andWhere('a.definition IN (:definitions)')
            ->andWhere('a.status = :valid')
            ->andWhere('a.origin = :human OR (a.origin = :machine AND a.originUserId IS NOT NULL)')
            ->setParameter('assets', $assetIds)
            ->setParameter('definitions', array_keys($targetsByDefinition))
            ->setParameter('valid', Attribute::STATUS_VALID)
            ->setParameter('human', Attribute::ORIGIN_HUMAN)
            ->setParameter('machine', Attribute::ORIGIN_MACHINE)
            ->addOrderBy('a.position', 'ASC')
            ->addOrderBy('a.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        $entities = $this->loadEntities($attributes, $targetsByDefinition);

        $values = [];
        foreach ($attributes as $attribute) {
            if (!$attribute->isValidated()) {
                continue;
            }
            foreach ($targetsByDefinition[$attribute->getDefinition()->getId()] ?? [] as $target) {
                if (!self::isOfTarget($attribute, $target)) {
                    continue;
                }
                $value = self::convertValue($target, (string) $attribute->getValue(), $entities);
                if (null === $value) {
                    continue;
                }
                $assetId = $attribute->getAsset()->getId();
                $current = $values[$assetId][$target->key] ?? [];
                if (in_array($value, $current, true) || (!$target->isMultiple() && [] !== $current)) {
                    continue;
                }
                $values[$assetId][$target->key][] = $value;
            }
        }

        return $values;
    }

    /**
     * The terms the targets may be given, by ID.
     *
     * @param Attribute[]                            $attributes
     * @param array<string, list<DescriptionTarget>> $targetsByDefinition
     *
     * @return array<string, AttributeEntity>
     */
    private function loadEntities(array $attributes, array $targetsByDefinition): array
    {
        $ids = [];
        foreach ($attributes as $attribute) {
            if (EntityAttributeType::NAME === $attribute->getDefinition()->getType()) {
                $ids[(string) $attribute->getValue()] = true;
            }
        }
        if ([] === $ids) {
            return [];
        }

        $vocabularies = [];
        foreach ($targetsByDefinition as $targets) {
            foreach ($targets as $target) {
                if (null !== $target->vocabulary) {
                    $vocabularies[$target->vocabulary->getList()->getId()][] = $target->vocabulary;
                }
            }
        }

        /** @var AttributeEntity[] $found */
        $found = array_values(array_filter(
            $this->attributeEntityRepository->findBy(['id' => array_keys($ids)]),
            static fn (AttributeEntity $entity): bool => isset($vocabularies[$entity->getList()?->getId()]),
        ));
        if ([] === $found) {
            return [];
        }
        // The paths of the labels
        $this->attributeEntityRepository->preloadAncestors($found);

        $entities = [];
        foreach ($found as $entity) {
            $accepted = array_any(
                $vocabularies[$entity->getList()?->getId()],
                static fn (EntityVocabulary $vocabulary): bool => null !== $vocabulary->getOfferedLabel($entity),
            );
            if ($accepted) {
                $entities[$entity->getId()] = $entity;
            }
        }

        return $entities;
    }

    private static function isOfTarget(Attribute $attribute, DescriptionTarget $target): bool
    {
        if (null === $target->locale) {
            return $attribute->isValidValue();
        }

        $locale = $attribute->getLocale();

        return null !== $locale && LocaleUtil::normalizeLocale($locale) === $target->locale;
    }

    /**
     * The value in the format the model answers, null when it cannot be given.
     *
     * @param array<string, AttributeEntity> $entities
     */
    private static function convertValue(DescriptionTarget $target, string $value, array $entities): string|int|float|bool|AttributeEntity|null
    {
        switch ($target->getType()) {
            case NumberAttributeType::NAME:
                return is_numeric($value) ? $value + 0 : null;
            case BooleanAttributeType::NAME:
                return match ($value) {
                    '1' => true,
                    '0' => false,
                    default => null,
                };
            case DateAttributeType::NAME:
                return DateUtil::normalizeDate($value)?->format('Y-m-d');
            case DateTimeAttributeType::NAME:
                return DateUtil::normalizeDate($value)?->format(\DateTimeInterface::ATOM);
            case EntityAttributeType::NAME:
                $entity = $entities[$value] ?? null;

                return null !== $entity && $entity->getList()->getId() === $target->vocabulary?->getList()->getId() ? $entity : null;
            default:
                $value = trim($value);
                if ('' === $value) {
                    return null;
                }

                return mb_strlen($value) > self::MAX_VALUE_LENGTH ? mb_substr($value, 0, self::MAX_VALUE_LENGTH).'…' : $value;
        }
    }

    /**
     * @param array<string, list<string|int|float|bool|AttributeEntity>> $values
     */
    private static function getSignature(array $values): string
    {
        $normalized = [];
        foreach ($values as $key => $items) {
            $items = array_map(static fn (mixed $item): mixed => $item instanceof AttributeEntity ? 'entity:'.$item->getId() : $item, $items);
            sort($items);
            $normalized[$key] = $items;
        }
        ksort($normalized);

        return json_encode($normalized, JSON_THROW_ON_ERROR);
    }
}
