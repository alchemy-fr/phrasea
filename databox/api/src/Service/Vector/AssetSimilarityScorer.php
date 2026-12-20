<?php

declare(strict_types=1);

namespace App\Service\Vector;

use App\Elasticsearch\AQL\AQLParser;
use App\Elasticsearch\AQL\ConditionOperatorEnum;
use App\Elasticsearch\BuiltInAttribute\SimilarBuiltInAttribute;
use App\Entity\Core\AssetEmbedding;
use App\Integration\Core\FaceRecognition\FaceMatcher;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Similarity of assets to the reference asset of a `@similar` search, on the scale of the
 * Elasticsearch kNN score of a cosine field: (1 + cosine) / 2.
 *
 * The score of a search hit cannot be used: it adds up the full-text relevance and the
 * similarity as soon as the search also has a query.
 */
final readonly class AssetSimilarityScorer
{
    public function __construct(
        private EntityManagerInterface $em,
        private AQLParser $AQLParser,
    ) {
    }

    /**
     * The asset the conditions rank the results by similarity to: the value of their single
     * `@similar = "<id>"` condition. Null when there is none, or when it does not rank the
     * results alone (inverted, combined with another expression, several references).
     *
     * @param array<string|array<string, mixed>> $conditions the conditions of the search input: AQL queries,
     *                                                       or objects with a "query" and the "inversed" and "disabled" flags
     */
    public function getReferenceAssetId(array $conditions): ?string
    {
        $referenceIds = [];
        foreach ($conditions as $condition) {
            if (is_array($condition)) {
                if (($condition['disabled'] ?? false) || ($condition['inversed'] ?? false)) {
                    continue;
                }
                $condition = $condition['query'] ?? '';
            }
            if (!is_string($condition) || !str_contains($condition, SimilarBuiltInAttribute::getKey())) {
                continue;
            }

            $data = $this->AQLParser->parse($condition)['data'] ?? null;
            if ('criteria' !== ($data['type'] ?? null)
                || SimilarBuiltInAttribute::getKey() !== ($data['leftOperand']['field'] ?? null)
                || ConditionOperatorEnum::EQUALS->value !== ($data['operator'] ?? null)
            ) {
                return null;
            }

            $value = $data['rightOperand']['literal'] ?? null;
            if (!is_string($value) || '' === $value) {
                return null;
            }
            $referenceIds[$value] = true;
        }

        return 1 === count($referenceIds) ? array_key_first($referenceIds) : null;
    }

    /**
     * @param string[] $assetIds
     *
     * @return array<string, float> the score of each asset having an embedding computed by the
     *                              same model as the one of the reference asset, by asset ID
     */
    public function score(string $referenceAssetId, array $assetIds): array
    {
        if (empty($assetIds)) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(e.asset) AS assetId, e.vector, e.model')
            ->from(AssetEmbedding::class, 'e')
            ->andWhere('e.asset IN (:ids)')
            ->setParameter('ids', array_values(array_unique([$referenceAssetId, ...$assetIds])))
            ->getQuery()
            ->getArrayResult();

        $embeddings = array_column($rows, null, 'assetId');
        $reference = $embeddings[$referenceAssetId] ?? null;
        if (null === $reference) {
            return [];
        }

        $scores = [];
        foreach ($assetIds as $assetId) {
            $embedding = $embeddings[$assetId] ?? null;
            if (null !== $embedding && $embedding['model'] === $reference['model']) {
                $scores[$assetId] = (1 + FaceMatcher::cosineSimilarity($reference['vector'], $embedding['vector'])) / 2;
            }
        }

        return $scores;
    }
}
