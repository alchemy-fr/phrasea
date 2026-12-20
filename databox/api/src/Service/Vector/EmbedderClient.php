<?php

declare(strict_types=1);

namespace App\Service\Vector;

use Alchemy\CoreBundle\Listener\ClientExceptionListener;
use App\Service\Fixture\FixtureAnalysisCache;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class EmbedderClient
{
    public function __construct(
        private readonly HttpClientInterface $similarityEmbedderClient,
        private readonly ClientExceptionListener $clientExceptionListener,
        private readonly FixtureAnalysisCache $fixtureAnalysisCache,
    ) {
    }

    /**
     * @return array{vector: float[], model: string, dim: int}
     */
    public function embedImageFile(string $path): array
    {
        return $this->fixtureAnalysisCache->remember('similarity', $path, function () use ($path): array {
            // The multipart body is built in memory (the image is at most a few MB): curl can only
            // resend a string body when a kept-alive connection closed by the embedder must be retried.
            $formData = new FormDataPart([
                'file' => DataPart::fromPath($path),
            ]);

            return $this->clientExceptionListener->wrapClientRequest(fn (): array => $this->similarityEmbedderClient->request('POST', '/embed', [
                'headers' => $formData->getPreparedHeaders()->toArray(),
                'body' => $formData->bodyToString(),
                'timeout' => 60,
            ])->toArray());
        });
    }

    /**
     * The model the embedder runs, as named in the results of embedImageFile() and embedText(), and
     * the length of its vectors.
     *
     * @return array{model: string, dim: int}
     */
    public function getModelInfo(): array
    {
        $health = $this->clientExceptionListener->wrapClientRequest(fn (): array => $this->similarityEmbedderClient->request('GET', '/healthz', [
            'timeout' => 5,
        ])->toArray());

        return [
            'model' => $health['model'],
            'dim' => $health['dim'],
        ];
    }

    /**
     * @return array{vector: float[], model: string, dim: int}
     */
    public function embedText(string $text): array
    {
        return $this->clientExceptionListener->wrapClientRequest(fn (): array => $this->similarityEmbedderClient->request('POST', '/embed-text', [
            'json' => [
                'text' => $text,
            ],
            // A user waits for the result of the search
            'timeout' => 10,
        ])->toArray());
    }
}
