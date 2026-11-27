<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

/**
 * The model declined to describe the asset: nothing is written.
 */
final class LlmRefusalException extends LlmException
{
}
