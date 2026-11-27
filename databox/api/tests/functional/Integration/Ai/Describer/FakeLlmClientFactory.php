<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Ai\Describer;

use App\Integration\Ai\Describer\Llm\DescriptionRequest;
use App\Integration\Ai\Describer\Llm\LlmClientFactory;
use App\Integration\Ai\Describer\Llm\LlmClientInterface;
use App\Integration\Ai\Describer\Llm\LlmSettings;

/**
 * Stands for every provider: answers the configured object and records the requests.
 */
class FakeLlmClientFactory extends LlmClientFactory implements LlmClientInterface
{
    private array $result = [];
    private ?\Throwable $exception = null;

    /**
     * @var array<array{request: DescriptionRequest, settings: LlmSettings}>
     */
    private array $requests = [];

    public function __construct()
    {
    }

    #[\Override]
    public function getClient(LlmSettings $settings): LlmClientInterface
    {
        return $this;
    }

    public function complete(DescriptionRequest $request, LlmSettings $settings): array
    {
        $this->requests[] = ['request' => $request, 'settings' => $settings];
        if (null !== $this->exception) {
            throw $this->exception;
        }

        return $this->result;
    }

    public function answer(array $result): void
    {
        $this->result = $result;
        $this->exception = null;
    }

    public function fail(\Throwable $exception): void
    {
        $this->exception = $exception;
    }

    /**
     * @return array<array{request: DescriptionRequest, settings: LlmSettings}>
     */
    public function getRequests(): array
    {
        return $this->requests;
    }
}
