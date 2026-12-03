<?php

declare(strict_types=1);

namespace App\Elasticsearch\Listener;

use App\Elasticsearch\PopulateMode;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Adds --switch-first to the populate command of FOS Elastica (see PopulatePassListener).
 *
 * The console binds the input before this event while ignoring the unknown options, then
 * binds it again, strictly, once the listeners have customized the definition.
 */
#[AsEventListener(event: ConsoleEvents::COMMAND)]
final readonly class PopulateSwitchFirstOptionListener
{
    public const string COMMAND = 'fos:elastica:populate';
    public const string OPTION = 'switch-first';

    public function __construct(
        private PopulateMode $populateMode,
    ) {
    }

    public function __invoke(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        if (null === $command) {
            return;
        }

        if ($command instanceof HelpCommand) {
            // The help describes the instance of the command held by the application
            $application = $command->getApplication();
            if (null !== $application && $application->has(self::COMMAND)) {
                self::addOption($application->get(self::COMMAND));
            }

            return;
        }

        if (self::COMMAND !== $command->getName()) {
            return;
        }

        self::addOption($command);
        $this->populateMode->setSwitchFirst($event->getInput()->hasParameterOption('--'.self::OPTION, true));
    }

    private static function addOption(Command $command): void
    {
        if ($command->getDefinition()->hasOption(self::OPTION)) {
            return;
        }

        $command->addOption(
            self::OPTION,
            null,
            InputOption::VALUE_NONE,
            'Switch the alias to the new, empty index before filling it: the old index is deleted (closed with --no-delete) right away, searches are incomplete until the end, and a failure leaves the partial index in place. Incompatible with --no-reset',
        );
    }
}
