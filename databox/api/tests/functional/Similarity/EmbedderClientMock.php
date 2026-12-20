<?php

declare(strict_types=1);

namespace App\Tests\Functional\Similarity;

use App\Entity\Core\AssetEmbedding;
use App\Service\Vector\EmbedderClient;
use Symfony\Component\HttpClient\Exception\TransportException;

class EmbedderClientMock extends EmbedderClient
{
    final public const string MODEL = 'mock';

    /**
     * Embedded as if the embedder were down.
     */
    final public const string UNAVAILABLE_TEXT = 'embedder down';

    /**
     * The axis of the vector of each known text: the results are cached across the tests, a text
     * must always have the same vector.
     */
    private const array TEXT_AXES = [
        'a helmet' => 0,
        'the rain' => 1,
    ];

    /**
     * @var string[] paths of the embedded images
     */
    private array $calls = [];

    private string $model = self::MODEL;
    private int $dim = AssetEmbedding::DIMS;

    public function __construct()
    {
    }

    public function setModel(string $model, int $dim = AssetEmbedding::DIMS): void
    {
        $this->model = $model;
        $this->dim = $dim;
    }

    public function getModelInfo(): array
    {
        return ['model' => $this->model, 'dim' => $this->dim];
    }

    public function embedImageFile(string $path): array
    {
        $this->calls[] = $path;

        return $this->createResult(0);
    }

    public function embedText(string $text): array
    {
        if (self::UNAVAILABLE_TEXT === $text) {
            throw new TransportException('Could not resolve host: similarity-embedder');
        }

        return $this->createResult(self::TEXT_AXES[$text] ?? throw new \LogicException(sprintf('No vector for the text "%s"', $text)));
    }

    /**
     * @return string[]
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    /**
     * @return array{vector: float[], model: string, dim: int}
     */
    private function createResult(int $axis): array
    {
        $vector = array_fill(0, $this->dim, 0.0);
        $vector[$axis] = 1.0;

        return [
            'vector' => $vector,
            'model' => $this->model,
            'dim' => $this->dim,
        ];
    }
}
