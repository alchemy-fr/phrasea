<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Attribute\Type\KeywordAttributeType;
use App\Elasticsearch\AQL\ConditionOperatorEnum;
use App\Elasticsearch\SimilarAssetSearch;
use App\Entity\Core\Asset;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Service\Vector\TextEmbeddingManager;
use Doctrine\ORM\EntityManagerInterface;
use Elastica\Query;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Ranks the assets by the similarity of their image to a phrase.
 */
#[AsTaggedItem(index: self::KEY)]
final class VisualBuiltInAttribute extends AbstractBuiltInAttribute implements CustomFilterQueryBuiltInAttributeInterface, ResetInterface
{
    public const string KEY = '@visual';
    public const int MAX_LENGTH = 500;

    private const int NUM_CANDIDATES = 500;

    private ?bool $enabled = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TextEmbeddingManager $textEmbeddingManager,
        private readonly SimilarAssetSearch $similarAssetSearch,
        /** Minimum cosine of an image with the phrase: a kNN search returns the nearest images, even unrelated */
        #[Autowire(env: 'float:SIMILARITY_TEXT_MIN_SCORE')]
        private readonly float $minScore,
    ) {
    }

    protected function getAggregationTranslationKey(): string
    {
        return 'visual';
    }

    public static function getName(): string
    {
        return 'visual';
    }

    public static function getKey(): string
    {
        return self::KEY;
    }

    public function getValueFromAsset(Asset $asset): mixed
    {
        return null;
    }

    #[\Override]
    public function getType(): string
    {
        return KeywordAttributeType::NAME;
    }

    #[\Override]
    public function isFacet(): bool
    {
        return false;
    }

    #[\Override]
    public function isSortable(): bool
    {
        return false;
    }

    /**
     * Without any similarity integration, no asset has an embedding.
     */
    #[\Override]
    public function isEnabled(): bool
    {
        return $this->enabled ??= null !== $this->em->getRepository(WorkspaceIntegration::class)->findOneBy([
            'integration' => SimilarityIntegration::getName(),
            'enabled' => true,
        ]);
    }

    public function reset(): void
    {
        $this->enabled = null;
    }

    public function isScoreBasedQuery(): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createFilterQuery(mixed $value, ConditionOperatorEnum $operator, array $options): Query\AbstractQuery
    {
        if (ConditionOperatorEnum::EQUALS !== $operator) {
            throw new BadRequestHttpException(sprintf('Operator "%s" is not supported for %s field', $operator->value, self::KEY));
        }

        if (!is_string($value) || '' === $value = trim($value)) {
            throw new BadRequestHttpException(sprintf('%s expects a phrase', self::KEY));
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new BadRequestHttpException(sprintf('The phrase of %s is limited to %d characters', self::KEY, self::MAX_LENGTH));
        }

        $textVector = $this->textEmbeddingManager->getTextVector($value);

        return $this->similarAssetSearch->createVectorKnnQuery(
            $options['userId'] ?? null,
            $options['groupIds'] ?? [],
            $textVector->vector,
            $textVector->model,
            self::NUM_CANDIDATES,
            $options[SimilarAssetSearch::OPT_SEARCH_FILTERS] ?? [],
        )->setSimilarity($this->minScore);
    }
}
