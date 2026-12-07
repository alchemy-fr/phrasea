<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

use App\Integration\IntegrationConfig;

/**
 * The provider, model and credentials of an AI describer integration.
 */
final readonly class LlmSettings
{
    public function __construct(
        public string $provider,
        public string $model,
        public ?string $baseUrl = null,
        public ?string $apiKey = null,
        public int $timeout = 120,
    ) {
    }

    public static function fromConfig(IntegrationConfig $config): self
    {
        $provider = (string) $config['provider'];
        $apiKey = $config['apiKey'];

        return new self(
            $provider,
            (string) $config['model'],
            LlmProvider::getBaseUrl($provider, $config['baseUrl']),
            is_string($apiKey) && '' !== trim($apiKey) ? trim($apiKey) : null,
            (int) $config['timeout'],
        );
    }

    /**
     * Stored with the values written (origin vendor context), never the key nor the URL.
     */
    public function getVendorContext(): string
    {
        return $this->provider.':'.$this->model;
    }
}
