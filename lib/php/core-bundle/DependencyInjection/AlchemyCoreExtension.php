<?php

namespace Alchemy\CoreBundle\DependencyInjection;

use Alchemy\CoreBundle\Command\MigrateStateCommand;
use Alchemy\CoreBundle\Doctrine\ServerTimingMiddleware;
use Alchemy\CoreBundle\Exception\IgnoreSentryExceptionInterface;
use Alchemy\CoreBundle\Health\Checker\DoctrineConnectionChecker;
use Alchemy\CoreBundle\Health\HealthCheckerInterface;
use Alchemy\CoreBundle\Message\Debug\SentryDebugHandler;
use Alchemy\CoreBundle\Message\PusherHandler;
use Alchemy\CoreBundle\Pusher\ChannelAuthorizerInterface;
use Alchemy\CoreBundle\Pusher\PusherFactory;
use Alchemy\CoreBundle\Pusher\PusherManager;
use Alchemy\CoreBundle\Pusher\RealtimeStatusProvider;
use ApiPlatform\Metadata\Exception\AccessDeniedException;
use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\DBAL\Types\ConversionException;
use Monolog\Processor\PsrLogMessageProcessor;
use Pusher\Pusher;
use Ramsey\Uuid\Doctrine\UuidType;
use Sentry\Monolog\Handler;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException as SerializerUnexpectedValueException;
use Symfony\Component\Serializer\Exception\UnsupportedFormatException;
use Symfony\Component\Yaml\Yaml;

/**
 * This is the class that loads and manages your bundle configuration.
 *
 * To learn more see {@link http://symfony.com/doc/current/cookbook/bundles/extension.html}
 */
class AlchemyCoreExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('alchemy_core.app_id', $config['app_id']);
        $container->setParameter('alchemy_core.app_name', $config['app_name']);

        $loader = new Loader\YamlFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));

        $loader->load('services.yaml');
        $loader->load('redis.yaml');
        $this->loadFixtures($container, $loader);

        $bundles = $container->getParameter('kernel.bundles');
        if (isset($bundles['ApiPlatformBundle'])) {
            $loader->load('api.yaml');
        }
        if (isset($bundles['MonologBundle'])) {
            $loader->load('monolog.yaml');
        }
        if (isset($bundles['DoctrineMigrationsBundle'])) {
            $container->autowire(MigrateStateCommand::class)->setAutoconfigured(true);
        }
        if (isset($bundles['DoctrineBundle'])) {
            $container->autowire(ServerTimingMiddleware::class)->setAutoconfigured(true);
        }

        if (!empty($config['app_url'])) {
            $container->setParameter('alchemy_core.app_url', $config['app_url']);
            $loader->load('router_listener.yaml');
        }

        if ($config['healthcheck']['enabled']) {
            $loader->load('healthcheck.yaml');
            $this->loadHealthCheckers($container);
        }

        if ($config['pusher']['enabled']) {
            $loader->load('pusher.yaml');

            if (class_exists(AsMessageHandler::class)) {
                $def = new Definition(PusherHandler::class);
                $def->setAutoconfigured(true);
                $def->setAutowired(true);
                $container->setDefinition(PusherHandler::class, $def);
            }

            $def = $container->getDefinition(PusherManager::class);
            $def->setArgument('$disabled', $config['pusher']['disabled']);
            $def = $container->getDefinition(RealtimeStatusProvider::class);
            $def->setArgument('$disabled', $config['pusher']['disabled']);

            $container->setParameter('alchemy_core.pusher.channel_prefix', $config['pusher']['channel_prefix']);
            $container->registerForAutoconfiguration(ChannelAuthorizerInterface::class)
                ->addTag(ChannelAuthorizerInterface::TAG);

            $this->loadPusher($container, $config['pusher']);
        }

        $bundles = $container->getParameter('kernel.bundles');
        if (isset($bundles['SentryBundle'])) {
            $loader->load('sentry.yaml');

            if (class_exists(AsMessageHandler::class)) {
                $container->setDefinition(SentryDebugHandler::class, new Definition(SentryDebugHandler::class));
            }

            $this->loadSentry($container);
        }
    }

    private function loadPusher(ContainerBuilder $container, array $config): void
    {
        if (!class_exists(Pusher::class)) {
            throw new InvalidArgumentException('Missing "pusher/pusher-php-server" dependency. Please run "composer require pusher/pusher-php-server"');
        }

        $def = new Definition(Pusher::class, [
            '$host' => $config['host'],
            '$key' => $config['key'],
            '$secret' => $config['secret'],
            '$appId' => $config['appId'],
            '$verifySsl' => $config['verifySsl'],
            '$port' => $config['port'],
            '$scheme' => $config['scheme'],
        ]);
        $def->setFactory([PusherFactory::class, 'create']);
        $container->setDefinition(Pusher::class, $def);
    }

    private function loadHealthCheckers(ContainerBuilder $container): void
    {
        $bundles = $container->getParameter('kernel.bundles');
        if (!isset($bundles['DoctrineBundle'])) {
            $container->removeDefinition(DoctrineConnectionChecker::class);
        }

        $container->registerForAutoconfiguration(HealthCheckerInterface::class)
            ->addTag(HealthCheckerInterface::TAG);
    }

    private function loadSentry(ContainerBuilder $container): void
    {
        $def = new Definition(PsrLogMessageProcessor::class);
        $def->addTag('monolog.processor', [
            'handler' => 'sentry',
        ]);
        $container->setDefinition(PsrLogMessageProcessor::class, $def);
    }

    private function loadFixtures(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $bundles = $container->getParameter('kernel.bundles');
        if (isset($bundles['AlchemyStorageBundle'], $bundles['HautelookAliceBundle'])) {
            $loader->load('fixtures.yaml');
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        $bundles = $container->getParameter('kernel.bundles');
        $env = $container->getParameter('kernel.environment');

        if (isset($bundles['MonologBundle'])) {
            $configFile = sprintf(
                '%s/monolog/%s.yaml',
                __DIR__.'/../Resources/config',
                $env
            );

            if (file_exists($configFile)) {
                $container->prependExtensionConfig('monolog', Yaml::parseFile($configFile)['monolog']);
            }
        }
        if (isset($bundles['FrameworkBundle'])) {
            $container->prependExtensionConfig('framework', [
                'disallow_search_engine_index' => false, // Header is added by NGINX
                'http_method_override' => false,
                'session' => [
                    'handler_id' => RedisSessionHandler::class,
                ],
                'trusted_proxies' => '%env(TRUSTED_PROXIES)%',
                'exceptions' => [
                    ConversionException::class => [
                        'status_code' => 404,
                        'log_level' => 'debug',
                    ],
                    // A malformed request body or filter is the client's problem: it
                    // already gets a 4xx, so keep it out of the error log (and out of
                    // Sentry, whose Monolog handler only listens from ERROR up).
                    BadRequestHttpException::class => [
                        'log_level' => 'info',
                    ],
                    NotEncodableValueException::class => [
                        'status_code' => 400,
                        'log_level' => 'info',
                    ],
                    SerializerUnexpectedValueException::class => [
                        'status_code' => 400,
                        'log_level' => 'info',
                    ],
                ],
            ]);
        }

        if (isset($bundles['SentryBundle'])) {
            $sentryConfig = [
                'tracing' => [
                    'dbal' => [
                        'enabled' => false,
                    ],
                ],
                'messenger' => [
                    'capture_soft_fails' => false,
                ],
                'options' => [
                    'environment' => '%env(SENTRY_ENVIRONMENT)%',
                    'release' => '%env(SENTRY_RELEASE)%',
                    'send_default_pii' => true,
                    'tags' => [
                        'app.name' => '%alchemy_core.app_name%',
                        'app.id' => '%alchemy_core.app_id%',
                    ],
                    'ignore_exceptions' => [
                        TooManyRequestsHttpException::class,
                        NotFoundHttpException::class,
                        AccessDeniedHttpException::class,
                        UnsupportedFormatException::class,
                        ValidationException::class,
                        UnauthorizedHttpException::class,
                        AccessDeniedException::class,
                        BadRequestHttpException::class,
                        HttpException::class,
                        MethodNotAllowedHttpException::class,
                        NotAcceptableHttpException::class,
                        IgnoreSentryExceptionInterface::class,
                        ConversionException::class,
                        RejectRedeliveredMessageException::class,
                    ],
                ],
            ];

            if ('prod' !== $env) {
                $sentryConfig['dsn'] = null;
            }
            $container->prependExtensionConfig('sentry', $sentryConfig);

            if (isset($bundles['MonologBundle'])) {
                $container->prependExtensionConfig('sentry', [
                    'register_error_handler' => false, // Disables the ErrorListener to avoid duplicated log in sentry
                    'register_error_listener' => false, // Disables the ErrorListener, ExceptionListener and FatalErrorListener integrations of the base PHP SDK
                ]);

                $container->prependExtensionConfig('monolog', [
                    'handlers' => [
                        'sentry' => [
                            'type' => 'service',
                            'id' => Handler::class,
                        ],
                    ],
                ]);
            }
        }

        if (isset($bundles['DoctrineBundle'])) {
            $container->prependExtensionConfig('doctrine', [
                'dbal' => [
                    'types' => [
                        'uuid' => UuidType::class,
                    ],
                ],
            ]);
        }

        if (isset($bundles['ApiPlatformBundle'])) {
            $container->prependExtensionConfig('api_platform', [
                'show_webby' => false,
                'path_segment_name_generator' => 'api_platform.path_segment_name_generator.dash',
                'swagger' => [
                    'versions' => [3],
                ],
                'enable_swagger_ui' => false,
                // No `oauth` block: the documentation page is rendered
                // server-side and API Platform embeds the whole oauth config,
                // in clear text, in the HTML served to the browser. It carried
                // the admin client secret, which leaked publicly (PS-1524).
                // The docs are kept as a read-only reference (no "Authorize"):
                // the admin client is confidential, so an in-browser token
                // exchange could not work without that secret anyway. Nothing
                // sensitive (secret, client id, Keycloak URL, realm) is sent.
                'collection' => [
                    'pagination' => [
                        'items_per_page_parameter_name' => 'limit',
                    ],
                ],
            ]);
        }
    }
}
