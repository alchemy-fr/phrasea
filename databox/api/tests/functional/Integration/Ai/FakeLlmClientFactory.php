<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Ai;

use App\Integration\Ai\Llm\LlmClientFactory;
use App\Integration\Ai\Llm\LlmClientInterface;
use App\Integration\Ai\Llm\LlmRequest;
use App\Integration\Ai\Llm\LlmSettings;

/**
 * Stands for every provider: answers the configured object and records the requests.
 */
class FakeLlmClientFactory extends LlmClientFactory implements LlmClientInterface
{
    /** @var array<string, mixed> */
    private array $result = [];
    private ?\Throwable $exception = null;

    /**
     * @var array<array{request: LlmRequest, settings: LlmSettings}>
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

    public function complete(LlmRequest $request, LlmSettings $settings): array
    {
        $this->requests[] = ['request' => $request, 'settings' => $settings];
        if (null !== $this->exception) {
            throw $this->exception;
        }

        return $this->result;
    }

    /**
     * @param array<string, mixed> $result
     */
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
     * @return array<array{request: LlmRequest, settings: LlmSettings}>
     */
    public function getRequests(): array
    {
        return $this->requests;
    }
}
