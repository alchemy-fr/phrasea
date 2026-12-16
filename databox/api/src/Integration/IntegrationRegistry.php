<?php

declare(strict_types=1);

namespace App\Integration;

use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

class IntegrationRegistry
{
    /**
     * @param ServiceProviderInterface<IntegrationInterface> $integrations a locator: an integration is only built
     *                                                                     when asked for, the serializer and the
     *                                                                     firewall depend on this registry
     */
    public function __construct(
        #[AutowireLocator(services: 'app.integration', indexAttribute: 'key')]
        private readonly ServiceProviderInterface $integrations,
    ) {
    }

    public function getIntegration(string $type): ?IntegrationInterface
    {
        return $this->integrations->has($type) ? $this->integrations->get($type) : null;
    }

    public function getStrictIntegration(string $integration): IntegrationInterface
    {
        return $this->getIntegration($integration) ?? throw new \InvalidArgumentException(sprintf('Integration "%s" not found', $integration));
    }

    /**
     * @return list<IntegrationInterface>
     */
    public function getSupportingIntegrations(IntegrationContext $context): array
    {
        $result = [];
        foreach ($this->getIntegrations() as $integration) {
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
        $integrations = [];
        foreach (array_keys($this->integrations->getProvidedServices()) as $type) {
            $integrations[$type] = $this->integrations->get($type);
        }

        return $integrations;
    }
}
