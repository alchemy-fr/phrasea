<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

class LlmClientFactory
{
    public function __construct(
        private readonly OpenAiCompatibleClient $openAiCompatibleClient,
        private readonly AnthropicClient $anthropicClient,
    ) {
    }

    public function getClient(LlmSettings $settings): LlmClientInterface
    {
        return LlmProvider::ANTHROPIC === $settings->provider ? $this->anthropicClient : $this->openAiCompatibleClient;
    }
}
