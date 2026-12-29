<?php

declare(strict_types=1);

namespace App\Configurator\Vendor\RabbitMq;

use App\Configurator\ConfiguratorInterface;
use App\Configurator\ConfigureContext;
use App\Service\ServiceWaiter;
use App\Util\EnvHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(priority: 20)]
final readonly class RabbitMqConfigurator implements ConfiguratorInterface
{
    public const string S3_EVENTS_VHOST = 's3events';

    /**
     * Prefix of the variables naming the user of the S3 events vhost (S3_EVENTS_RABBITMQ_USER).
     */
    private const string S3_EVENTS_ACCOUNT = 's3_events';

    /**
     * Prefix of the consumer timeout policies managed here: the others are left untouched.
     */
    public const string CONSUMER_TIMEOUT_POLICY = 'phrasea-consumer-timeout';

    /**
     * First version accepting "consumer-timeout" in a policy.
     */
    public const string CONSUMER_TIMEOUT_MIN_VERSION = '3.12.0';

    public function __construct(
        private RabbitMqManager $rabbitMqManager,
        private array $symfonyApplications,
        private ServiceWaiter $serviceWaiter,
    ) {
    }

    public static function getName(): string
    {
        return 'rabbitmq';
    }

    public function configure(OutputInterface $output, ConfigureContext $context): void
    {
        $this->synchronize($output);
    }

    public function synchronize(OutputInterface $output): void
    {
        $consumerTimeouts = ConsumerTimeouts::fromEnv();
        $administrator = EnvHelper::getEnvOrThrow('RABBITMQ_USER');
        $accounts = $this->getAccounts($administrator);

        $this->rabbitMqManager->awaitService($output);
        $managementUrl = EnvHelper::getEnv('RABBITMQ_MANAGEMENT_URL') ?: EnvHelper::getEnvOrThrow('RABBITMQ_CONSOLE_URL');
        $this->serviceWaiter->waitForService($output, $managementUrl);

        $version = $this->rabbitMqManager->getVersion();
        $supportsConsumerTimeouts = version_compare($version, self::CONSUMER_TIMEOUT_MIN_VERSION, '>=');
        if (!$supportsConsumerTimeouts) {
            $output->writeln(sprintf('<comment>RabbitMQ %s does not accept "consumer-timeout" in a policy (%s or later required): consumer timeouts skipped, the server default applies to every queue.</comment>', $version, self::CONSUMER_TIMEOUT_MIN_VERSION));
        }

        foreach ($this->symfonyApplications as $symfonyApplication) {
            $vhost = EnvHelper::getEnvOrThrow(sprintf('%s_RABBITMQ_VHOST', strtoupper($symfonyApplication)));
            $this->rabbitMqManager->addVhost($vhost);
            $this->rabbitMqManager->setPermissions($vhost, $administrator);
            $output->writeln(sprintf('RabbitMQ vhost created for %s application: %s', $symfonyApplication, $vhost));
            $this->synchronizeAccount($output, $vhost, $accounts[$symfonyApplication]);

            if ($supportsConsumerTimeouts) {
                $this->synchronizeConsumerTimeouts($output, $vhost, $consumerTimeouts->forApplication($symfonyApplication));
            }
        }

        $s3EventVhostName = self::S3_EVENTS_VHOST;
        $this->rabbitMqManager->addVhost($s3EventVhostName);
        $this->rabbitMqManager->setPermissions($s3EventVhostName, $administrator);
        $output->writeln(sprintf('RabbitMQ vhost created for S3 events: %s', $s3EventVhostName));
        $this->synchronizeAccount($output, $s3EventVhostName, $accounts[self::S3_EVENTS_ACCOUNT]);

        $this->rabbitMqManager->createExchange(
            $s3EventVhostName,
            $s3EventVhostName,
            type: 'direct',
            durable: true
        );
        $output->writeln(sprintf('RabbitMQ exchange created for S3 events: %s', $s3EventVhostName));

        $this->rabbitMqManager->declareQueue(
            $s3EventVhostName,
            $s3EventVhostName,
            durable: true
        );
        $output->writeln(sprintf('RabbitMQ queue created for S3 events: %s', $s3EventVhostName));

        $this->rabbitMqManager->declareBinding(
            $s3EventVhostName,
            $s3EventVhostName,
            $s3EventVhostName,
        );
        $output->writeln('RabbitMQ binding created for S3 events');
    }

    /**
     * The user of each application and the one of the S3 events, read from `<PREFIX>_RABBITMQ_USER` and
     * `<PREFIX>_RABBITMQ_PASSWORD`. Each one only gets its own vhost: none may be the administrator, nor
     * the user of another vhost.
     *
     * @return array<string, array{user: string, password: string}>
     */
    private function getAccounts(string $administrator): array
    {
        $accounts = [];
        $variables = [];
        foreach ([...$this->symfonyApplications, self::S3_EVENTS_ACCOUNT] as $name) {
            $variable = sprintf('%s_RABBITMQ_USER', strtoupper($name));
            $user = EnvHelper::getEnvOrThrow($variable);
            if ($user === $administrator) {
                throw new \RuntimeException(sprintf('%s is the RabbitMQ administrator (RABBITMQ_USER): give it a user of its own.', $variable));
            }
            if (isset($variables[$user])) {
                throw new \RuntimeException(sprintf('%s and %s name the same RabbitMQ user: each vhost has a user of its own.', $variables[$user], $variable));
            }
            $variables[$user] = $variable;

            $accounts[$name] = [
                'user' => $user,
                'password' => EnvHelper::getEnvOrThrow(sprintf('%s_RABBITMQ_PASSWORD', strtoupper($name))),
            ];
        }

        return $accounts;
    }

    /**
     * @param array{user: string, password: string} $account
     */
    private function synchronizeAccount(OutputInterface $output, string $vhost, array $account): void
    {
        $this->rabbitMqManager->setUser($account['user'], $account['password']);
        $this->rabbitMqManager->setPermissions($vhost, $account['user']);
        $output->writeln(sprintf('RabbitMQ user "%s" ready (vhost: %s)', $account['user'], $vhost));
    }

    /**
     * Only one policy applies to a queue, the one with the highest priority: the catch-all gets priority 0,
     * the policies of the listed queues priority 1.
     *
     * @param array<string, int> $timeouts seconds per queue, ConsumerTimeouts::ANY_QUEUE for the catch-all
     */
    private function synchronizeConsumerTimeouts(OutputInterface $output, string $vhost, array $timeouts): void
    {
        $wanted = [];
        foreach ($timeouts as $queue => $seconds) {
            $queue = (string) $queue;
            if (ConsumerTimeouts::ANY_QUEUE === $queue) {
                $name = self::CONSUMER_TIMEOUT_POLICY;
                $pattern = '.*';
                $priority = 0;
            } else {
                $name = self::CONSUMER_TIMEOUT_POLICY.'-'.$queue;
                $pattern = '^'.preg_quote($queue).'$';
                $priority = 1;
            }

            $this->rabbitMqManager->setPolicy($vhost, $name, $pattern, ['consumer-timeout' => $seconds * 1000], $priority);
            $wanted[$name] = true;
        }

        foreach ($this->rabbitMqManager->listPolicies($vhost) as $policy) {
            $name = $policy['name'];
            if (!isset($wanted[$name])
                && (self::CONSUMER_TIMEOUT_POLICY === $name || str_starts_with($name, self::CONSUMER_TIMEOUT_POLICY.'-'))) {
                $this->rabbitMqManager->deletePolicy($vhost, $name);
            }
        }

        $output->writeln(sprintf('RabbitMQ consumer timeouts set on vhost %s: %s', $vhost, implode(', ', array_map(
            static fn (string|int $queue, int $seconds): string => sprintf('%s=%ds', $queue, $seconds),
            array_keys($timeouts),
            $timeouts,
        )) ?: 'none'));
    }
}
