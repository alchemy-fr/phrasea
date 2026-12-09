<?php

declare(strict_types=1);

namespace App\Integration;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

class IntegrationRegistry
{
    /**
     * @var array<string, IntegrationInterface>
     */
    private array $integrations;

    /**
     * @param iterable<string, IntegrationInterface> $integrations
     */
    public function __construct(
        #[AutowireIterator(tag: 'app.integration', indexAttribute: 'key')]
        iterable $integrations,
    ) {
        $this->integrations = $integrations instanceof \Traversable ? iterator_to_array($integrations) : $integrations;
    }

    public function getIntegration(string $type): ?IntegrationInterface
    {
        return $this->integrations[$type] ?? null;
    }

    public function getStrictIntegration(string $integration): IntegrationInterface
    {
        if (!isset($this->integrations[$integration])) {
            throw new \InvalidArgumentException(sprintf('Integration "%s" not found', $integration));
        }

        return $this->getIntegration($integration);
    }

    /**
     * @return list<IntegrationInterface>
     */
    public function getSupportingIntegrations(IntegrationContext $context): array
    {
        $result = [];
        foreach ($this->integrations as $integration) {
            if ($integration instanceof UserActionsIntegrationInterface
                && in_array($context, $integration->getSupportedContexts(), true)
            ) {
                $result[] = $integration;
            }
        }

        return $result;
    }

    /**
     * @return array<string, IntegrationInterface>
     */
    public function getIntegrations(): array
    {
        return $this->integrations;
    }
}
