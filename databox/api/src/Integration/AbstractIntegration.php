<?php

declare(strict_types=1);

namespace App\Integration;

use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatableInterface;

abstract class AbstractIntegration implements IntegrationInterface
{
    private ValidatorInterface $validator;

    #[Required]
    public function setValidator(ValidatorInterface $validator): void
    {
        $this->validator = $validator;
    }

    public function validateConfiguration(IntegrationConfig $config): void
    {
    }

    public function normalizeConfiguration(array $config, ?Workspace $workspace): array
    {
        return $config;
    }

    public function denormalizeConfiguration(array $config, ?Workspace $workspace): array
    {
        return $config;
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
    }

    public function generateConfigurationDefaults(array $userConfig): array
    {
        return $userConfig;
    }

    public function prepareDuplicateConfiguration(array $config): array
    {
        return $config;
    }

    public static function requiresWorkspace(): bool
    {
        return true;
    }

    /**
     * Translated in the "integrations" domain, under "<integration name>.description".
     */
    public static function getDescription(): TranslatableInterface
    {
        return new TranslatableMessage(static::getName().'.description', domain: 'integrations');
    }

    public static function getCategories(): array
    {
        return [IntegrationCategory::Other];
    }

    public function getConfigurationInfo(IntegrationConfig $config): array
    {
        return [];
    }

    protected function createBudgetLimitConfigNode(
        bool $defaultEnabled = false,
        int $limit = 10,
        string $interval = '1 day',
    ): NodeDefinition {
        $treeBuilder = new TreeBuilder('budgetLimit');

        $root = $treeBuilder->getRootNode();

        if ($defaultEnabled) {
            $root->canBeDisabled();
        } else {
            $root->canBeEnabled();
        }

        $root
            ->children()
                ->enumNode('policy')
                    ->defaultValue('sliding_window')
                    ->values(ApiBudgetLimiter::POLICIES)
                ->end()
                ->integerNode('limit')
                    ->defaultValue($limit)
                ->end()
                ->scalarNode('interval')
                    ->defaultValue($interval)
                    ->example([
                        '12 hours',
                        '3 months',
                        '1 day',
                        '1 year',
                    ])
                    ->info('Analyze all incoming assets automatically')
                ->end()
            ->end()
        ;

        return $treeBuilder->getRootNode();
    }

    public function resolveClientConfiguration(WorkspaceIntegration $workspaceIntegration, IntegrationConfig $config): array
    {
        return [];
    }

    /**
     * @param IntegrationConfig|array<string, mixed> $array
     * @param Constraint|list<Constraint>            $constraints
     */
    protected function validate(IntegrationConfig|array $array, string $property, Constraint|array $constraints): void
    {
        $violations = $this->validator->validate($array[$property] ?? null, $constraints);

        if ($violations->count() > 0) {
            $a = [];
            foreach ($violations as $violation) {
                /* @var ConstraintViolation $violation */
                $a[] = $violation->getMessage();
            }

            throw new InvalidConfigurationException(sprintf('%s: %s', $property, implode("\n", $a)));
        }
    }

    public function getSupportedContexts(): array
    {
        return [];
    }
}
