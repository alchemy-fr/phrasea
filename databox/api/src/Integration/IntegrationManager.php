<?php

declare(strict_types=1);

namespace App\Integration;

use App\Documentation\ConfigurationReferenceDumper;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Config\ConfigSchemaCustomizerInterface;
use App\Integration\Config\ConfigSchemaDumper;
use App\Integration\Config\ConfigWidget;
use App\Integration\Env\EnvResolver;
use App\Security\Voter\WorkspaceIntegrationVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

readonly class IntegrationManager
{
    public function __construct(
        private IntegrationRegistry $integrationRegistry,
        private EntityManagerInterface $em,
        private EnvResolver $envResolver,
        private Security $security,
        private ConfigurationReferenceDumper $referenceDumper,
        private ConfigSchemaDumper $schemaDumper,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     */
    public function callIntegrationFunction(string $integrationId, string $func, array $args): void
    {
        $workspaceIntegration = $this->loadIntegration($integrationId);
        $integration = $this->integrationRegistry->getStrictIntegration($workspaceIntegration->getIntegration());
        $config = $this->getConfiguration($workspaceIntegration, $integration);

        call_user_func([$integration, $func], $config, $args);
    }

    public function handleAction(WorkspaceIntegration $workspaceIntegration, string $action, Request $request): Response
    {
        if (!$this->security->isGranted(WorkspaceIntegrationVoter::INTERACT, $workspaceIntegration)) {
            throw new AccessDeniedHttpException('Cannot interact with this integration');
        }

        $integration = $this->integrationRegistry->getStrictIntegration($workspaceIntegration->getIntegration());
        if (!$integration instanceof UserActionsIntegrationInterface) {
            throw new BadRequestHttpException(sprintf('Integration "%s" does not support user actions', $workspaceIntegration->getIntegration()));
        }

        $config = $this->getConfiguration($workspaceIntegration, $integration);

        return $integration->handleUserAction($action, $request, $config) ?? new JsonResponse();
    }

    public function loadIntegration(string $id): WorkspaceIntegration
    {
        $integration = $this->em->find(WorkspaceIntegration::class, $id);
        if (!$integration instanceof WorkspaceIntegration) {
            throw new \InvalidArgumentException(sprintf('Workspace integration "%s" not found', $id));
        }

        return $integration;
    }

    /**
     * @return list<WorkspaceIntegration>
     */
    public function findIntegrationsOfContext(IntegrationContext $context): array
    {
        $types = $this->integrationRegistry->getSupportingIntegrations($context);

        return $this->em->getRepository(WorkspaceIntegration::class)
            ->findBy([
                'integration' => array_map(fn (IntegrationInterface $integration): string => $integration::getName(), $types),
                'enabled' => true,
            ]);
    }

    public function getIntegrationConfiguration(WorkspaceIntegration $workspaceIntegration): IntegrationConfig
    {
        return $this->getConfiguration(
            $workspaceIntegration,
            $this->integrationRegistry->getStrictIntegration($workspaceIntegration->getIntegration())
        );
    }

    public function validateIntegration(WorkspaceIntegration $workspaceIntegration): void
    {
        $integration = $this->integrationRegistry->getStrictIntegration($workspaceIntegration->getIntegration());
        if (null === $workspaceIntegration->getWorkspace() && $integration::requiresWorkspace()) {
            throw new InvalidConfigurationException(sprintf('Integration "%s" must have a workspace', $integration::getDisplayName()));
        }

        $config = $this->getConfiguration(
            $workspaceIntegration,
            $integration
        );

        $config->validateReferences();
        $integration->validateConfiguration($config);

        // Resolves the rendition names the configuration refers to: an unknown one is invalid
        $integration->normalizeConfiguration($workspaceIntegration->getConfig(), $workspaceIntegration->getWorkspace());
    }

    /**
     * @return list<array{label: string, description: string, value: string}>
     */
    public function getIntegrationConfigInfo(WorkspaceIntegration $workspaceIntegration): array
    {
        $integration = $this->integrationRegistry->getStrictIntegration($workspaceIntegration->getIntegration());
        $config = $this->getConfiguration(
            $workspaceIntegration,
            $integration
        );

        return $integration->getConfigurationInfo($config);
    }

    private function buildConfiguration(IntegrationInterface $integration): NodeInterface
    {
        $treeBuilder = new TreeBuilder('root');
        $integration->buildConfiguration($treeBuilder->getRootNode()->children());

        return $treeBuilder->buildTree();
    }

    public function getIntegrationReference(IntegrationInterface $integration): string
    {
        $treeBuilder = new TreeBuilder('root');
        $integration->buildConfiguration($treeBuilder->getRootNode()->children());

        return $this->referenceDumper->dumpTree($treeBuilder);
    }

    /**
     * The configuration tree described for the client form.
     *
     * @return array<string, mixed>
     */
    public function getIntegrationSchema(IntegrationInterface $integration): array
    {
        $schema = $this->schemaDumper->dump($this->buildConfiguration($integration));

        if ($integration instanceof ConfigSchemaCustomizerInterface) {
            $schema = $integration->customizeConfigSchema($schema);
        }

        return $schema;
    }

    private function getConfiguration(WorkspaceIntegration $workspaceIntegration, IntegrationInterface $integration): IntegrationConfig
    {
        $node = $this->buildConfiguration($integration);

        $processor = new Processor();
        $config = $processor->process($node, ['root' => $workspaceIntegration->getConfig()]);

        $urlDefaults = $defaults = $secretKeys = $apiReadKeys = [];
        foreach ($node instanceof ArrayNode ? $node->getChildren() : [] as $name => $child) {
            if ($child->hasDefaultValue()) {
                $defaults[$name] = $child->getDefaultValue();
            }
            if (!$child instanceof BaseNode) {
                continue;
            }
            if ($child->getAttribute(ConfigWidget::ATTR_URL)) {
                $urlDefaults[$name] = $defaults[$name] ?? null;
            }
            if ($child->getAttribute(ConfigWidget::ATTR_SECRET)) {
                $secretKeys[] = $name;
            }
            if ($child->getAttribute(ConfigWidget::ATTR_READ_BY_API)) {
                $apiReadKeys[] = $name;
            }
        }

        return new IntegrationConfig(
            $config,
            $workspaceIntegration,
            $integration,
            $this->envResolver,
            $urlDefaults,
            $defaults,
            $secretKeys,
            $apiReadKeys,
        );
    }
}
