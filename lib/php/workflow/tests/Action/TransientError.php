<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Action;

use Alchemy\Workflow\Exception\RetryableJobExceptionInterface;

final class TransientError extends \RuntimeException implements RetryableJobExceptionInterface
{
}
