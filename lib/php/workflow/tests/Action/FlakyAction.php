<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Action;

use Alchemy\Workflow\Executor\Action\ActionInterface;
use Alchemy\Workflow\Executor\RunContext;

/**
 * Throws the given errors on its successive calls, then succeeds.
 */
final class FlakyAction implements ActionInterface
{
    public int $calls = 0;

    /**
     * @param list<\Throwable> $errors
     */
    public function __construct(private readonly array $errors = [])
    {
    }

    public function handle(RunContext $context): void
    {
        $error = $this->errors[$this->calls++] ?? null;
        if (null !== $error) {
            throw $error;
        }
    }
}
