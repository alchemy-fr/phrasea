<?php

declare(strict_types=1);

namespace App\Tests\Functional\Schedule;

use App\Automation\Schedule\DispatchDueAutomations;
use App\Consumer\Handler\RemoteInbox\DispatchDueRemoteInboxes;
use App\Schedule\MainSchedule;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;

/**
 * Guards against a renamed command silently dropping out of the schedule.
 */
final class MainScheduleTest extends KernelTestCase
{
    public function testScheduleRunsTheExpectedTasks(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel);

        $schedule = self::getContainer()->get(MainSchedule::class)->getSchedule();

        $tasks = [];
        foreach ($schedule->getRecurringMessages() as $recurringMessage) {
            $context = new MessageContext('main', $recurringMessage->getId(), $recurringMessage->getTrigger(), new \DateTimeImmutable());
            foreach ($recurringMessage->getMessages($context) as $message) {
                if (!$message instanceof RunCommandMessage) {
                    $tasks[] = get_debug_type($message);
                    continue;
                }
                $name = explode(' ', $message->input, 2)[0];
                $this->assertSame($name, $application->find($name)->getName());
                $tasks[] = $name;
            }
        }

        $expected = [
            DispatchDueAutomations::class,
            DispatchDueRemoteInboxes::class,
            'alchemy:notifier:digest:flush',
            'app:integration:renew-tokens',
            'app:file:unblock-analyses',
            'app:trash:empty',
            'app:audit-log:purge',
            'app:attribute-versions:purge',
            'alchemy:storage:prune-multipart-uploads',
        ];
        sort($expected);
        sort($tasks);
        $this->assertSame($expected, $tasks);
    }
}
