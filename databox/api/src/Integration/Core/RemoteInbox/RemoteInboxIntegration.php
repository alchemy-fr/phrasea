<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Export\RemoteDestinationConfig;
use App\Automation\Export\RemoteFilesystemFactory;
use App\Consumer\Handler\RemoteInbox\PollRemoteInbox;
use App\Integration\AbstractIntegration;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationDataManager;
use App\Integration\UserActionsIntegrationInterface;
use App\Security\Secrets\SecretKeyUnavailableException;
use App\Service\Import\Profile\ImportProfileConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Polls the incoming directory of a supplier (SFTP, FTP or S3) and imports the files delivered
 * there through an asset import, as the webhook of core.asset_import does: one integration
 * per supplier, its import profile (mapping, defaults…) set in its configuration.
 *
 * The fields of an entry come from, by increasing priority: the path patterns, the manifest
 * row, the sidecar files of the file. See RemoteInboxPoller.
 */
#[AsTaggedItem(index: self::NAME)]
class RemoteInboxIntegration extends AbstractIntegration implements UserActionsIntegrationInterface
{
    public const string NAME = 'core.remote_inbox';

    public const string ACTION_POLL = 'poll';
    public const string ACTION_RETRY_FAILED = 'retry-failed';

    public const string DATA_LAST_POLLED_AT = 'lastPolledAt';
    public const string DATA_POLL_QUEUED_AT = 'pollQueuedAt';

    public const string DEFAULT_MANIFEST_PATTERN = '^(.*/)?manifest[^/]*\.(csv|ndjson|jsonl|json)$';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IntegrationDataManager $integrationDataManager,
        private readonly MessageBusInterface $bus,
        private readonly RemoteInboxPoller $poller,
        #[Autowire(param: 'alchemy_notifier.client_url')]
        private readonly string $clientUrl = '',
    ) {
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $builder->append(self::buildSourceNode());

        $builder
            ->scalarNode('incomingDir')
                ->defaultValue('')
                ->info('The directory where the supplier delivers, relative to the root (the root itself by default)')
                ->example('incoming')
            ->end()
            ->scalarNode('processedDir')
                ->defaultValue('processed')
                ->info('Where the imported files are moved (onSuccess: move), relative to the root; never walked, even inside the incoming directory')
            ->end()
            ->scalarNode('failedDir')
                ->defaultValue('failed')
                ->info('Where the refused files are moved with a "<file>.error.txt" (onFailure: move), relative to the root; never walked')
            ->end()
            ->enumNode('onSuccess')
                ->values([RemoteInboxLayout::ON_SUCCESS_MOVE, RemoteInboxLayout::ON_SUCCESS_DELETE, RemoteInboxLayout::ON_SUCCESS_KEEP])
                ->defaultValue(RemoteInboxLayout::ON_SUCCESS_MOVE)
                ->info('What becomes of an imported (or already imported) file: moved to the processed directory, deleted, or kept in place (taken again only once modified)')
            ->end()
            ->enumNode('onFailure')
                ->values([RemoteInboxLayout::ON_FAILURE_MOVE, RemoteInboxLayout::ON_FAILURE_KEEP])
                ->defaultValue(RemoteInboxLayout::ON_FAILURE_MOVE)
                ->info('What becomes of a refused file: moved to the failed directory, or kept in place (taken again once modified, or by "Retry failed files")')
            ->end()
            ->booleanNode('datedSubfolders')
                ->defaultTrue()
                ->info('Moves the files under a "<Y-m-d>/" subfolder of the processed and failed directories')
            ->end()
            ->integerNode('pollInterval')
                ->defaultValue(5)
                ->min(1)
                ->info('Minutes between two polls')
            ->end()
            ->integerNode('stableDelay')
                ->defaultValue(60)
                ->min(0)
                ->info('Seconds a file must stay unmodified to be taken (a file whose size changed since the previous poll waits as well)')
            ->end()
            ->arrayNode('include')
                ->info('Only the files whose path (relative to the incoming directory) matches one of these regular expressions are taken: another file listed by a manifest is refused')
                ->example('\.(jpe?g|tiff?|mp4)$')
                ->scalarPrototype()->end()
            ->end()
            ->arrayNode('exclude')
                ->info('The files whose path matches one of these regular expressions are never taken: when listed by a manifest, they are refused')
                ->example('^drafts/')
                ->scalarPrototype()->end()
            ->end()
            ->arrayNode('pathPatterns')
                ->info('Regular expressions with named groups, matched against the path of the file: the groups of the first matching one become fields of the entry (besides "path", "dir", "filename", "basename" and "extension")')
                ->example('^(?<brand>[^/]+)/(?<season>[^/]+)/(?<sku>[A-Z0-9]+)_')
                ->scalarPrototype()->end()
            ->end()
            ->scalarNode('collectionPath')
                ->defaultValue('{dir}')
                ->info('The collection path of the assets ("{field}" placeholders): "{dir}" reproduces the tree of the supplier under the collection; empty for the collection itself')
                ->example('{brand}/{season}')
            ->end()
            ->arrayNode('manifest')
                ->addDefaultsIfNotSet()
                ->info('A manifest lists the files of a delivery (CSV, NDJSON or JSON, one row per file): its files are imported together once all of them are there')
                ->children()
                    ->scalarNode('pattern')
                        ->defaultValue(self::DEFAULT_MANIFEST_PATTERN)
                        ->info('The regular expression telling a manifest by its path')
                    ->end()
                    ->scalarNode('fileField')
                        ->defaultValue('file')
                        ->info('The field of a row giving its file, relative to the directory of the manifest')
                    ->end()
                    ->enumNode('csvDelimiter')
                        ->values([null, ',', ';', "\t", '|'])
                        ->defaultNull()
                        ->info('The delimiter of a CSV manifest (detected from the header row by default)')
                    ->end()
                    ->integerNode('timeout')
                        ->defaultValue(24)
                        ->min(1)
                        ->info('Hours a manifest waits for its files: then the missing ones fail and the manifest is settled')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('sidecar')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')
                        ->defaultTrue()
                        ->info('Reads "<file>.json", "<file>.xml" (fields) and "<file>.sha256", "<file>.md5" (checksum) next to each file')
                    ->end()
                ->end()
            ->end()
        ;

        ImportProfileConfiguration::build($builder, '{path}');
    }

    /**
     * The server of the supplier, with the options of RemoteDestinationConfig.
     */
    private static function buildSourceNode(): NodeDefinition
    {
        $root = new TreeBuilder('source')->getRootNode();
        $root
            ->isRequired()
            ->info('The server of the supplier: the options of the chosen protocol only are read');
        $source = $root->children();
        $source->enumNode('protocol')->values(RemoteFilesystemFactory::PROTOCOLS)->isRequired()->end();

        $sftp = $source->arrayNode('sftp')->children();
        $sftp->scalarNode('host')->example('sftp.supplier.com')->end();
        $sftp->integerNode('port')->min(1)->max(65535)->example('22')->end();
        $sftp->scalarNode('username')->end();
        self::addSecretNode($sftp, 'password', 'The password, or a private key below');
        self::addSecretNode($sftp, 'privateKey', 'The content of the private key (PEM or OpenSSH)');
        self::addSecretNode($sftp, 'passphrase', 'The passphrase of the private key');
        $sftp->scalarNode('hostFingerprint')->info('The fingerprint of the host key (MD5 or SHA256), checked at connection')->end();
        $sftp->scalarNode('root')->info('The root directory on the server')->end();

        $ftp = $source->arrayNode('ftp')->children();
        $ftp->scalarNode('host')->example('ftp.supplier.com')->end();
        $ftp->integerNode('port')->min(1)->max(65535)->example('21')->end();
        $ftp->scalarNode('username')->end();
        self::addSecretNode($ftp, 'password', 'The password');
        $ftp->booleanNode('ssl')->info('FTPS (explicit TLS)')->end();
        $ftp->booleanNode('passive')->info('Passive mode (true by default)')->end();
        $ftp->scalarNode('root')->info('The root directory on the server')->end();

        $s3 = $source->arrayNode('s3')->children();
        $s3->scalarNode('bucket')->end();
        $s3->scalarNode('region')->example('eu-west-1')->end();
        $s3->scalarNode('endpoint')->info('For an S3-compatible service (MinIO…)')->example('https://s3.supplier.com')->end();
        $s3->booleanNode('pathStyle')->info('Path-style URLs (MinIO…)')->end();
        $s3->scalarNode('accessKeyId')->end();
        self::addSecretNode($s3, 'secretAccessKey', 'The secret access key');

        return $root;
    }

    private static function addSecretNode(NodeBuilder $builder, string $name, string $info): void
    {
        $builder
            ->scalarNode($name)
                ->info($info)
                ->attribute(ConfigWidget::ATTR_SECRET, true)
            ->end();
    }

    #[\Override]
    public function validateConfiguration(IntegrationConfig $config): void
    {
        $source = $config['source'] ?? [];
        // Secrets are never required by RemoteDestinationConfig: a reference is not validated as a value
        foreach (RemoteDestinationConfig::SECRET_FIELDS as $field) {
            [$protocol, $key] = explode('.', $field, 2);
            if (is_string($source[$protocol][$key] ?? null) && IntegrationConfig::hasReference($source[$protocol][$key])) {
                $source[$protocol][$key] = null;
            }
        }
        try {
            RemoteDestinationConfig::validate($source);
        } catch (ValidationException $e) {
            $violation = $e->getConstraintViolationList()[0] ?? null;
            $exception = new InvalidConfigurationException(null !== $violation ? (string) $violation->getMessage() : $e->getMessage());
            $exception->setPath('root.source'.(null !== $violation && '' !== $violation->getPropertyPath() ? '.'.$violation->getPropertyPath() : ''));

            throw $exception;
        }

        foreach (['incomingDir', 'processedDir', 'failedDir'] as $key) {
            if (in_array('..', explode('/', str_replace('\\', '/', (string) ($config[$key] ?? ''))), true)) {
                throw self::createException($key, sprintf('"%s" cannot contain ".."', $key));
            }
        }

        $layout = RemoteInboxLayout::fromConfig($config);
        $targets = [];
        if (RemoteInboxLayout::ON_SUCCESS_MOVE === $layout->onSuccess) {
            $targets['processedDir'] = $layout->processedDir;
        }
        if (RemoteInboxLayout::ON_FAILURE_MOVE === $layout->onFailure) {
            $targets['failedDir'] = $layout->failedDir;
        }
        foreach ($targets as $key => $dir) {
            if ('' === $dir) {
                throw self::createException($key, sprintf('"%s" is required to move the files there', $key));
            }
            // Inside the incoming directory, it is left out of the walk; containing it, it would hide it
            if ($dir === $layout->incomingDir || ('' !== $layout->incomingDir && RemoteInboxLayout::isInside($layout->incomingDir, $dir))) {
                throw self::createException($key, sprintf('"%s" cannot be the incoming directory, nor contain it', $key));
            }
        }

        foreach (['include', 'exclude', 'pathPatterns'] as $key) {
            foreach ($config[$key] ?? [] as $i => $pattern) {
                if (!PathPatternMatcher::isValid((string) $pattern)) {
                    throw self::createException($key.'.'.$i, sprintf('Invalid regular expression "%s"', $pattern));
                }
            }
        }
        $manifestPattern = (string) ($config['manifest']['pattern'] ?? '');
        if ('' !== $manifestPattern && !PathPatternMatcher::isValid($manifestPattern)) {
            throw self::createException('manifest.pattern', sprintf('Invalid regular expression "%s"', $manifestPattern));
        }

        ImportProfileConfiguration::validate($config, $this->em);
    }

    public function handleUserAction(string $action, Request $request, IntegrationConfig $config): ?Response
    {
        return match ($action) {
            self::ACTION_POLL => $this->runNow($config, false),
            self::ACTION_RETRY_FAILED => $this->runNow($config, true),
            default => throw new BadRequestHttpException(sprintf('Unsupported action "%s"', $action)),
        };
    }

    /**
     * Polls at once (the answer tells the files taken, or why the server cannot be reached),
     * unless the configuration refers to secrets, which only the workers decrypt: then queued.
     */
    private function runNow(IntegrationConfig $config, bool $retryFailed): JsonResponse
    {
        try {
            $result = $this->poller->run($config, $retryFailed);
        } catch (SecretKeyUnavailableException) {
            $this->bus->dispatch(new PollRemoteInbox($config->getIntegrationId(), $retryFailed));

            return new JsonResponse(['queued' => true]);
        } catch (RemoteInboxUnavailableException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse($result);
    }

    #[\Override]
    public function getConfigurationInfo(IntegrationConfig $config): array
    {
        $workspaceIntegration = $config->getWorkspaceIntegration();
        $lastPolledAt = $this->integrationDataManager->findOneBy([
            'integration' => $workspaceIntegration->getId(),
            'object' => null,
            'name' => self::DATA_LAST_POLLED_AT,
        ])?->getValue();
        $errors = $workspaceIntegration->getLastErrors();
        $lastError = end($errors);

        $info = [
            [
                'label' => 'Last poll',
                'description' => 'When the incoming directory was last polled.',
                'value' => is_string($lastPolledAt) ? $lastPolledAt : 'Never',
            ],
            [
                'label' => 'Last error',
                'description' => 'The last error reaching the server (the integration is disabled after 3 of them).',
                'value' => is_array($lastError) ? sprintf('%s: %s', $lastError['date'] ?? '', $lastError['message'] ?? '') : 'None',
            ],
        ];

        if (null !== $workspaceId = $config->getWorkspaceId()) {
            $info[] = [
                'label' => 'Imports',
                'description' => 'The imports of the delivered files, with the errors of each entry.',
                'value' => rtrim($this->clientUrl, '/').sprintf('/workspaces/%s/manage/imports', $workspaceId),
            ];
        }

        return $info;
    }

    public static function getDisplayName(): string
    {
        return 'Remote inbox (SFTP, FTP, S3)';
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

    private static function createException(string $path, string $message): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException($message);
        $e->setPath('root.'.$path);

        return $e;
    }
}
