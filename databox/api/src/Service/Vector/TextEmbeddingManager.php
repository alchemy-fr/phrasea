<?php

declare(strict_types=1);

namespace App\Service\Vector;

use App\Entity\Core\AssetEmbedding;
use App\Exception\SimilarityEmbedderUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Embeds the phrases of the image searches in natural language, with the model of the images.
 */
class TextEmbeddingManager
{
    private const int VECTOR_TTL = 86400;

    /**
     * How long a change of the model of the embedder may go unnoticed.
     */
    private const int MODEL_TTL = 60;
    private const string MODEL_CACHE_KEY = 'model';

    public function __construct(
        private readonly EmbedderClient $embedderClient,
        #[Autowire(service: 'text_embedding.cache')]
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SimilarityEmbedderUnavailableException
     */
    public function getTextVector(string $text): TextVector
    {
        $text = self::normalizeText($text);

        try {
            $model = $this->cache->get(self::MODEL_CACHE_KEY, function (ItemInterface $item): string {
                $item->expiresAfter(self::MODEL_TTL);

                return $this->embedderClient->getModelInfo()['model'];
            });

            $result = $this->cache->get(
                'text.'.hash('xxh128', $model."\0".$text),
                function (ItemInterface $item, bool &$save) use ($text, $model): array {
                    $item->expiresAfter(self::VECTOR_TTL);
                    $result = $this->embedderClient->embedText($text);
                    // The model changed since it was cached: the key is the one of the former model
                    $save = $result['model'] === $model && AssetEmbedding::DIMS === $result['dim'];

                    return $result;
                },
            );
        } catch (ExceptionInterface $e) {
            $this->logger->error('The similarity embedder cannot embed a text', ['exception' => $e]);

            throw new SimilarityEmbedderUnavailableException($e);
        }

        if ($result['model'] !== $model) {
            $this->cache->delete(self::MODEL_CACHE_KEY);
        }

        if (AssetEmbedding::DIMS !== $result['dim']) {
            $this->logger->error('The model of the similarity embedder has an unsupported number of dimensions', [
                'model' => $result['model'],
                'dim' => $result['dim'],
                'expected' => AssetEmbedding::DIMS,
            ]);

            throw new SimilarityEmbedderUnavailableException();
        }

        return new TextVector($result['vector'], $result['model']);
    }

    /**
     * Two phrases that only differ by their spaces or by the encoding of their accents are the same.
     */
    private static function normalizeText(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }
}
