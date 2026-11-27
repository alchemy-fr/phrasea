<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

/**
 * A failure that does not depend on the configuration (unreachable provider, rate limit, invalid
 * answer…): the job fails, the integration stays enabled.
 */
class LlmException extends \RuntimeException
{
}
