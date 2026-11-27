<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

use App\Notification\UserNotifyableException;

interface LlmClientInterface
{
    /**
     * @return array<string, mixed> the decoded JSON object answered by the model
     *
     * @throws UserNotifyableException when the provider refuses the credentials
     * @throws LlmRefusalException     when the model declines to answer
     * @throws LlmException            on any other failure (unreachable provider, rate limit, invalid answer…)
     */
    public function complete(DescriptionRequest $request, LlmSettings $settings): array;
}
