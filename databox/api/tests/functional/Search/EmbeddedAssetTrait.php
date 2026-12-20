<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Core\Workspace;
use Elastica\Document;

trait EmbeddedAssetTrait
{
    /**
     * @param float[]|null         $vector
     * @param array<string, mixed> $options
     */
    protected function createEmbeddedAsset(Workspace $workspace, string $name, ?array $vector, array $options = [], string $model = 'test'): Asset
    {
        $asset = $this->createAsset(array_merge($options, [
            'workspace' => $workspace,
            'name' => $name,
            'public' => true,
            'no_flush' => true,
        ]));
        if (null !== $vector) {
            $embedding = new AssetEmbedding();
            $embedding->setAsset($asset);
            $embedding->setVector($vector);
            $embedding->setModel($model);
            self::getEntityManager()->persist($embedding);
        }
        self::getEntityManager()->flush();

        return $asset;
    }

    /**
     * @param array<int, float> $components
     *
     * @return float[]
     */
    protected static function vector(array $components): array
    {
        $vector = array_fill(0, AssetEmbedding::DIMS, 0.0);
        foreach ($components as $i => $value) {
            $vector[$i] = $value;
        }

        return $vector;
    }

    /**
     * Indexes copies of the document of an asset, which exist in Elasticsearch only.
     */
    protected static function indexCopies(Asset $asset, int $count): void
    {
        $index = self::$documentIndices['asset'];
        $data = $index->getDocument($asset->getId())->getData();
        $index->addDocuments(array_map(
            static fn (int $i): Document => new Document(sprintf('00000000-0000-4000-8000-%012d', $i), $data),
            range(1, $count),
        ));
        $index->refresh();
    }
}
