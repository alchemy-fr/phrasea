<?php

declare(strict_types=1);

namespace App\OperationTask\Task;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Elasticsearch\AttributeValueSearch;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\EntityListAudit;
use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Service\Asset\Attribute\AttributeEntity\Audit\DuplicateTermDetector;
use App\Service\Asset\Attribute\AttributeEntity\Audit\TermScorer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Audits the approved terms of an entity list for the user who asked for it (see EntityListAudit):
 * their examples, the diversity of their images, the acceptance of their AI suggestions, and the
 * probable duplicates. The placeholders and the depths that no attribute accepts are left out.
 *
 * A worker has no token: the payload carries the user, their groups and the definitions bound to
 * the list they may read, resolved when the audit was asked for. Everything is counted in the asset
 * index with these rights, an administrator's included; Doctrine only loads the image embeddings of
 * the sampled assets. The terms go by batches, the report is only written at the end: a cancelled
 * audit leaves the previous one in place.
 */
#[AsTaggedItem(index: self::NAME)]
final readonly class AuditEntityListTask implements OperationTaskInterface
{
    public const string NAME = 'audit_entity_list';

    /**
     * Version of the report format.
     */
    public const int REPORT_VERSION = 1;

    private const int BATCH_SIZE = 100;

    /**
     * Ancestors shown in the path of a term.
     */
    private const int MAX_PATH_DEPTH = 10;

    public function __construct(
        private EntityManagerInterface $em,
        private AttributeDefinitionRepository $attributeDefinitionRepository,
        private AttributeValueSearch $attributeValueSearch,
        private DuplicateTermDetector $duplicateTermDetector,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public function validate(array $payload): void
    {
        foreach (['listId', 'userId'] as $key) {
            if (empty($payload[$key] ?? null) || !is_string($payload[$key])) {
                throw new BadRequestHttpException(sprintf('%s is required', $key));
            }
        }
        foreach (['groupIds', 'definitionIds'] as $key) {
            if (!is_array($payload[$key] ?? null)) {
                throw new BadRequestHttpException(sprintf('%s must be a list', $key));
            }
        }
    }

    public function handle(array $payload, RunContext $context): void
    {
        $listId = (string) $payload['listId'];
        $userId = (string) $payload['userId'];
        /** @var string[] $groupIds */
        $groupIds = array_values(array_map('strval', $payload['groupIds']));
        /** @var string[] $definitionIds */
        $definitionIds = array_values(array_map('strval', $payload['definitionIds']));

        $list = DoctrineUtil::findStrict($this->em, EntityList::class, $listId);
        $definitions = $this->attributeDefinitionRepository->getWorkspaceDefinitionOfEntity($list->getWorkspaceId(), $listId);
        $terms = $this->loadTerms($listId, $definitions);

        $context->start(count($terms));

        $measures = [];
        foreach (array_chunk($terms, self::BATCH_SIZE) as $batch) {
            $measures += $this->measure(array_column($batch, 'id'), $userId, $groupIds, $definitionIds);
            $this->em->clear();
            $context->advance(count($batch));
        }

        $duplicates = $this->duplicateTermDetector->detect($terms);
        $duplicateIds = [];
        foreach ($duplicates as $group) {
            foreach ($group['ids'] as $id) {
                $duplicateIds[$id] = true;
            }
        }

        $summary = array_fill_keys(TermScorer::ALERTS, 0);
        $diversityMeasured = false;
        $entries = [];
        foreach ($terms as $term) {
            $m = $measures[$term['id']] ?? ['values' => 0, 'validated' => 0, 'accepted' => 0, 'declined' => 0, 'similarity' => null];
            $score = TermScorer::score($m['values'], $m['validated'], $m['accepted'], $m['declined'], $m['similarity'], isset($duplicateIds[$term['id']]));
            foreach ($score['alerts'] as $alert) {
                ++$summary[$alert];
            }
            $diversityMeasured = $diversityMeasured || null !== $m['similarity'];
            $entries[] = [
                'id' => $term['id'],
                'value' => $term['value'],
                'path' => $term['path'],
                'depth' => $term['depth'],
                'values' => $m['values'],
                'examples' => $m['validated'],
                'accepted' => $m['accepted'],
                'declined' => $m['declined'],
                'similarity' => $m['similarity'],
                'diversity' => $score['diversity'],
                'acceptance' => $score['acceptance'],
                'score' => $score['score'],
                'alerts' => $score['alerts'],
            ];
        }

        // Stops here if the audit was cancelled meanwhile
        $context->finish();

        $this->writeReport($listId, $userId, [
            'version' => self::REPORT_VERSION,
            'definitionCount' => count($definitionIds),
            'termCount' => count($entries),
            'diversityMeasured' => $diversityMeasured,
            'thresholds' => [
                'examplesTarget' => TermScorer::EXAMPLES_TARGET,
                'minExamples' => TermScorer::MIN_EXAMPLES,
                'sampleSize' => TermScorer::SAMPLE_SIZE,
                'similarityNoDiversity' => TermScorer::SIMILARITY_NO_DIVERSITY,
                'similarityFullDiversity' => TermScorer::SIMILARITY_FULL_DIVERSITY,
                'similarityHeterogeneous' => TermScorer::SIMILARITY_HETEROGENEOUS,
                'minDecisions' => TermScorer::MIN_DECISIONS,
                'acceptanceLow' => TermScorer::ACCEPTANCE_LOW,
                'weightExamples' => TermScorer::WEIGHT_EXAMPLES,
                'weightDiversity' => TermScorer::WEIGHT_DIVERSITY,
                'weightAcceptance' => TermScorer::WEIGHT_ACCEPTANCE,
                'oneLetterMinLength' => DuplicateTermDetector::ONE_LETTER_MIN_LENGTH,
            ],
            'summary' => $summary,
            'terms' => $entries,
            'duplicates' => $duplicates,
        ]);
    }

    /**
     * The approved terms of the list, but the placeholders and the depths no definition accepts
     * (every depth when no definition uses the list yet: they are all unused), with their ancestors.
     *
     * @param AttributeDefinition[] $definitions
     *
     * @return list<array{id: string, value: string, translations: ?array<string, string>, synonyms: ?array<string, list<string>>, note: ?string, parentId: ?string, depth: int, path: list<string>}>
     */
    private function loadTerms(string $listId, array $definitions): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('e.id', 'e.value', 'e.translations', 'e.synonyms', 'e.note', 'IDENTITY(e.parent) AS parentId', 'e.hierarchyDepth', 'e.placeholder', 'e.status')
            ->from(AttributeEntity::class, 'e')
            ->andWhere('e.list = :list')
            ->setParameter('list', $listId)
            ->addOrderBy('e.hierarchyDepth', 'ASC')
            ->addOrderBy('e.position', 'ASC')
            ->addOrderBy('e.value', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        /** @var array<string, array{value: string, parentId: ?string, placeholder: bool}> $nodes */
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[(string) $row['id']] = [
                'value' => (string) $row['value'],
                'parentId' => null !== $row['parentId'] ? (string) $row['parentId'] : null,
                'placeholder' => (bool) $row['placeholder'],
            ];
        }

        $terms = [];
        foreach ($rows as $row) {
            if (AttributeEntity::STATUS_APPROVED !== (int) $row['status'] || $row['placeholder']) {
                continue;
            }
            $depth = (int) $row['hierarchyDepth'];
            if ([] !== $definitions && !array_any($definitions, static fn (AttributeDefinition $d): bool => $d->acceptsHierarchyDepth($depth))) {
                continue;
            }

            $id = (string) $row['id'];
            $path = [];
            $ancestorId = $nodes[$id]['parentId'];
            while (null !== $ancestorId && isset($nodes[$ancestorId]) && count($path) < self::MAX_PATH_DEPTH) {
                if (!$nodes[$ancestorId]['placeholder']) {
                    array_unshift($path, $nodes[$ancestorId]['value']);
                }
                $ancestorId = $nodes[$ancestorId]['parentId'];
            }

            $terms[] = [
                'id' => $id,
                'value' => (string) $row['value'],
                'translations' => $row['translations'],
                'synonyms' => $row['synonyms'],
                'note' => $row['note'],
                'parentId' => $nodes[$id]['parentId'],
                'depth' => $depth,
                'path' => $path,
            ];
        }

        return $terms;
    }

    /**
     * @param string[] $ids
     * @param string[] $groupIds
     * @param string[] $definitionIds
     *
     * @return array<string, array{values: int, validated: int, accepted: int, declined: int, similarity: ?float}>
     */
    private function measure(array $ids, string $userId, array $groupIds, array $definitionIds): array
    {
        $counts = $this->attributeValueSearch->countAudit($userId, $groupIds, $definitionIds, $ids);

        $sampled = array_values(array_filter($ids, static fn (string $id): bool => ($counts[$id]['validated'] ?? 0) >= TermScorer::MIN_EXAMPLES));
        $samples = $this->attributeValueSearch->sampleValidatedAssets($userId, $groupIds, $definitionIds, $sampled, TermScorer::SAMPLE_SIZE);
        $embeddings = $this->loadEmbeddings(array_values(array_unique(array_merge(...array_values($samples)))));

        $measures = [];
        foreach ($counts as $id => $count) {
            $similarity = null;
            if (isset($samples[$id])) {
                // Only the vectors of a same model compare: the most represented one
                $byModel = [];
                foreach ($samples[$id] as $assetId) {
                    if (isset($embeddings[$assetId])) {
                        $byModel[$embeddings[$assetId]['model']][] = $embeddings[$assetId]['vector'];
                    }
                }
                usort($byModel, static fn (array $a, array $b): int => count($b) <=> count($a));
                $similarity = [] !== $byModel ? TermScorer::meanSimilarity($byModel[0]) : null;
            }
            $measures[(string) $id] = $count + ['similarity' => $similarity];
        }

        return $measures;
    }

    /**
     * @param string[] $assetIds
     *
     * @return array<string, array{vector: list<float>, model: string}>
     */
    private function loadEmbeddings(array $assetIds): array
    {
        if ([] === $assetIds) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(e.asset) AS assetId', 'e.vector', 'e.model')
            ->from(AssetEmbedding::class, 'e')
            ->andWhere('e.asset IN (:ids)')
            ->setParameter('ids', $assetIds)
            ->getQuery()
            ->getArrayResult();

        $embeddings = [];
        foreach ($rows as $row) {
            $embeddings[(string) $row['assetId']] = ['vector' => array_values($row['vector']), 'model' => (string) $row['model']];
        }

        return $embeddings;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function writeReport(string $listId, string $userId, array $report): void
    {
        $this->em->clear();
        $list = $this->em->find(EntityList::class, $listId);
        if (null === $list) {
            // Deleted during the audit
            return;
        }

        $audit = $this->em->getRepository(EntityListAudit::class)->findOneBy(['list' => $listId, 'ownerId' => $userId]);
        if (null === $audit) {
            $audit = new EntityListAudit();
            $audit->setList($list);
            $audit->setOwnerId($userId);
        }
        $audit->setGeneratedAt(new \DateTimeImmutable());
        $audit->setReport($report);
        $this->em->persist($audit);
        $this->em->flush();
    }
}
