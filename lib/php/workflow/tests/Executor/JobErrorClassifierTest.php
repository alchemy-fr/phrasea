<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Executor;

use Alchemy\Workflow\Exception\JobRefusalExceptionInterface;
use Alchemy\Workflow\Exception\UnrecoverableJobExceptionInterface;
use Alchemy\Workflow\Executor\JobErrorClassifier;
use Alchemy\Workflow\Tests\Action\TransientError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

class JobErrorClassifierTest extends TestCase
{
    #[DataProvider('getErrors')]
    public function testIsRetryable(\Throwable $error, bool $expected): void
    {
        $this->assertSame($expected, new JobErrorClassifier()->isRetryable($error));
    }

    public static function getErrors(): array
    {
        $final = new class('final') extends \RuntimeException implements UnrecoverableJobExceptionInterface {};

        return [
            'unknown error' => [new \RuntimeException('bug'), false],
            'transient' => [new TransientError('transient'), true],
            'final' => [$final, false],
            'refusal' => [new class('refused') extends \RuntimeException implements JobRefusalExceptionInterface {}, false],
            'AMQP server unreachable' => [new TransportException('Could not connect to the AMQP server'), true],
            'recoverable Messenger error' => [new RecoverableMessageHandlingException('later'), true],
            'unrecoverable Messenger error' => [new UnrecoverableMessageHandlingException('never'), false],
            'transient previous' => [new \RuntimeException('Unable to write file', 0, new TransientError('503')), true],
            'final previous' => [new \RuntimeException('wrapped', 0, $final), false],
            'first verdict wins' => [new TransientError('transient', 0, $final), true],
        ];
    }
}
