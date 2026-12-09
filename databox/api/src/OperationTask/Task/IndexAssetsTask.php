<?php

namespace App\OperationTask\Task;

use App\Elasticsearch\AssetIndexer;
use App\Elasticsearch\AssetIndexOrphanCleaner;
use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
final readonly class IndexAssetsTask implements OperationTaskInterface
{
    public const string NAME = 'index_assets';

    public function __construct(
        private AssetIndexer $assetIndexer,
        private AssetIndexOrphanCleaner $orphanCleaner,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): void
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, RunContext $context): void
    {
        $assetId = $payload['assetId'] ?? null;
        $workspaceId = $payload['workspaceId'] ?? null;

        $this->assetIndexer->index($context, $assetId, $workspaceId);

        // Also when the database has no asset left in the scope (deleted workspace)
        $removed = $this->orphanCleaner->removeOrphans($assetId, $workspaceId);
        $context->getOutput()->writeln(sprintf('<info>Removed %d orphan document(s) from the index.</info>', $removed));
    }
}
