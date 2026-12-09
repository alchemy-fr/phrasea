<?php

declare(strict_types=1);

namespace App\Integration\Core\AssetImport;

use App\Integration\AbstractIntegration;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Service\Import\Profile\ImportProfileConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Exposes a webhook receiving import instructions (JSON or NDJSON), authenticated by an API key.
 * The entries go through the import profile of the integration (see ImportProfileConfiguration).
 */
#[AsTaggedItem(index: self::NAME)]
class AssetImportIntegration extends AbstractIntegration
{
    public const string NAME = 'core.asset_import';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $builder
            ->scalarNode('securityKey')
                ->cannotBeEmpty()
                ->info('The key to send in the "Authorization: ApiKey <key>" header of the webhook requests')
                ->attribute(ConfigWidget::ATTR_SECRET, true)
                ->attribute(ConfigWidget::ATTR_READ_BY_API, true)
            ->end()
        ;

        ImportProfileConfiguration::build($builder);
    }

    #[\Override]
    public function generateConfigurationDefaults(array $userConfig): array
    {
        $userConfig['securityKey'] ??= bin2hex(random_bytes(32));

        return $userConfig;
    }

    /**
     * A security key must not be shared by two integrations.
     */
    #[\Override]
    public function prepareDuplicateConfiguration(array $config): array
    {
        unset($config['securityKey']);

        return $this->generateConfigurationDefaults($config);
    }

    #[\Override]
    public function validateConfiguration(IntegrationConfig $config): void
    {
        ImportProfileConfiguration::validate($config, $this->em);
    }

    #[\Override]
    public function getConfigurationInfo(IntegrationConfig $config): array
    {
        return [
            [
                'label' => 'Webhook URL',
                'description' => 'The URL receiving the import instructions (POST).',
                'value' => $this->urlGenerator->generate('integration_asset_import_webhook', [
                    'integrationId' => $config->getIntegrationId(),
                ], UrlGeneratorInterface::ABSOLUTE_URL),
            ],
            [
                'label' => 'Authorization Scheme',
                'description' => 'Authenticate the requests with the "Authorization: ApiKey <Security Key>" header.',
                'value' => 'ApiKey',
            ],
            [
                'label' => 'Security Key',
                'description' => 'The key of the Authorization header.',
                'value' => $config->getClientValue('securityKey') ?? 'Not set',
            ],
            [
                'label' => 'Formats',
                'description' => 'The Content-Type of the request body: one entry per line (NDJSON) or a JSON list of entries.',
                'value' => 'application/x-ndjson, application/json',
            ],
        ];
    }

    public static function getDisplayName(): string
    {
        return 'Asset import';
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Ingest,
        ];
    }

    public static function getName(): string
    {
        return self::NAME;
    }
}
