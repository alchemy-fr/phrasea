<?php

declare(strict_types=1);

namespace App\Command;

use App\Consumer\Handler\Similarity\SimilarityEmbed;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Integration\IntegrationManager;
use App\Service\Vector\AssetEmbeddingManager;
use App\Service\Vector\EmbedderClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

#[AsCommand(
    name: 'app:similarity:index',
    description: 'Backfill asset embeddings for workspaces having the similarity integration enabled'
)]
class SimilarityIndexCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IntegrationManager $integrationManager,
        private readonly AssetEmbeddingManager $assetEmbeddingManager,
        private readonly MessageBusInterface $bus,
        private readonly EmbedderClient $embedderClient,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Limit to a workspace ID', name: 'workspace', shortcut: 'w')]
        ?string $workspaceId = null,
        #[Option('Compute embeddings synchronously instead of dispatching messages')]
        bool $sync = false,
        #[Option('Force re-computation of embeddings even if they already exist')]
        bool $force = false,
        #[Option('Only re-compute the embeddings computed by another model than the current one of the embedder')]
        bool $outdated = false,
    ): int {
        if ($force && $outdated) {
            $io->error('The options --force and --outdated cannot be used together');

            return Command::INVALID;
        }

        $currentModel = null;
        if ($outdated) {
            try {
                ['model' => $currentModel, 'dim' => $dims] = $this->embedderClient->getModelInfo();
            } catch (ExceptionInterface $e) {
                $io->error(sprintf('Cannot get the model of the embedder: %s', $e->getMessage()));

                return Command::FAILURE;
            }

            if (AssetEmbedding::DIMS !== $dims) {
                $io->error(sprintf('The model "%s" of the embedder computes vectors of %d dimensions: the asset index only accepts %d dimensions', $currentModel, $dims, AssetEmbedding::DIMS));

                return Command::FAILURE;
            }
        }

        $criteria = [
            'integration' => SimilarityIntegration::getName(),
            'enabled' => true,
        ];

        $workspaceIntegrations = $this->em->getRepository(WorkspaceIntegration::class)->findBy($criteria);
        if (empty($workspaceIntegrations)) {
            $io->warning('No enabled similarity integration found');

            return Command::SUCCESS;
        }

        $count = 0;
        foreach ($workspaceIntegrations as $workspaceIntegration) {
            $workspace = $workspaceIntegration->getWorkspace();
            if (null === $workspace) {
                continue;
            }
            if (null !== $workspaceId && $workspace->getId() !== $workspaceId) {
                continue;
            }

            $config = $this->integrationManager->getIntegrationConfiguration($workspaceIntegration);
            $rendition = $config['rendition'];

            $io->section(sprintf('Workspace "%s"', $workspace->getName()));

            $queryBuilder = $this->em->createQueryBuilder()
                ->select('a.id')
                ->from(Asset::class, 'a')
                ->andWhere('a.workspace = :ws')
                ->andWhere('a.deletedAt IS NULL')
                ->setParameter('ws', $workspace->getId());
            if ($outdated) {
                $queryBuilder
                    ->innerJoin(AssetEmbedding::class, 'e', Join::WITH, 'e.asset = a.id')
                    ->andWhere('e.model != :model')
                    ->setParameter('model', $currentModel);
            }
            $assetIds = $queryBuilder->getQuery()->toIterable();

            foreach ($assetIds as $r) {
                $assetId = (string) $r['id'];
                if ($sync) {
                    $asset = $this->em->find(Asset::class, $assetId);
                    $done = $this->assetEmbeddingManager->embedAsset($asset, $rendition, $force || $outdated);
                    $io->writeln(sprintf('%s %s', $assetId, $done ? '<info>OK</info>' : '<comment>skipped</comment>'));
                    $this->em->clear();
                } else {
                    $this->bus->dispatch(new SimilarityEmbed($assetId, $rendition, $force || $outdated));
                }
                ++$count;
            }
        }

        $io->success(sprintf('%d asset(s) %s', $count, $sync ? 'processed' : 'queued'));

        return Command::SUCCESS;
    }
}
