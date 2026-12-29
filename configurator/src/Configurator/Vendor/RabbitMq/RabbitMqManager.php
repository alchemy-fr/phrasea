<?php

namespace App\Configurator\Vendor\RabbitMq;

use App\Util\EnvHelper;
use App\Util\HttpClientUtil;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class RabbitMqManager
{
    public function __construct(
        private HttpClientInterface $rabbitmqClient,
    ) {
    }

    public function addVhost(string $name): void
    {
        $this->rabbitmqClient->request('PUT', 'vhosts/'.urlencode($name));
    }

    /**
     * Creates the user or resets its password; it gets no tag, hence no access to the management API.
     */
    public function setUser(string $name, #[\SensitiveParameter] string $password): void
    {
        $this->rabbitmqClient->request('PUT', 'users/'.urlencode($name), [
            'json' => [
                'password' => $password,
                'tags' => '',
            ],
        ]);
    }

    public function setPermissions(string $vhost, string $user): void
    {
        $this->rabbitmqClient->request('PUT', sprintf('permissions/%s/%s', urlencode($vhost), urlencode($user)), [
            'json' => [
                'configure' => '.*',
                'write' => '.*',
                'read' => '.*',
            ],
        ]);
    }

    public function createExchange(string $vhost, string $exchangeName, string $type, ?bool $durable): void
    {
        $this->rabbitmqClient->request('PUT', sprintf('exchanges/%s/%s', urlencode($vhost), urlencode($exchangeName)), [
            'json' => [
                'type' => $type,
                'durable' => $durable,
            ],
        ]);
    }

    public function declareQueue(string $vhost, string $queueName, ?bool $durable): void
    {
        $this->rabbitmqClient->request('PUT', sprintf('queues/%s/%s', urlencode($vhost), urlencode($queueName)), [
            'json' => [
                'auto_delete' => false,
                'durable' => $durable,
            ],
        ]);
    }

    public function declareBinding(string $vhost, string $exchangeName, string $queueName, string $routingKey = ''): void
    {
        $this->rabbitmqClient->request('POST', sprintf('bindings/%s/e/%s/q/%s', urlencode($vhost), urlencode($exchangeName), urlencode($queueName)), [
            'json' => [
                'routing_key' => $routingKey,
            ],
        ]);
    }

    public function setPolicy(string $vhost, string $name, string $pattern, array $definition, int $priority, string $applyTo = 'queues'): void
    {
        $this->rabbitmqClient->request('PUT', sprintf('policies/%s/%s', urlencode($vhost), urlencode($name)), [
            'json' => [
                'pattern' => $pattern,
                'apply-to' => $applyTo,
                'definition' => $definition,
                'priority' => $priority,
            ],
        ]);
    }

    /**
     * @return list<array{name: string, pattern: string, apply-to: string, definition: array<string, mixed>, priority: int}>
     */
    public function listPolicies(string $vhost): array
    {
        return $this->rabbitmqClient->request('GET', sprintf('policies/%s', urlencode($vhost)))->toArray();
    }

    public function deletePolicy(string $vhost, string $name): void
    {
        $response = $this->rabbitmqClient->request('DELETE', sprintf('policies/%s/%s', urlencode($vhost), urlencode($name)));
        if (404 === $response->getStatusCode()) {
            return;
        }

        $response->getHeaders();
    }

    public function getVersion(): string
    {
        return $this->rabbitmqClient->request('GET', 'overview')->toArray()['rabbitmq_version'];
    }

    public function awaitService(OutputInterface $output): void
    {
        HttpClientUtil::waitForHostPort($output, EnvHelper::getEnvOrThrow('RABBITMQ_HOST'), (int) EnvHelper::getEnvOrThrow('RABBITMQ_PORT'));
    }
}
