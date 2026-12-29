<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\DependencyInjection;

use Alchemy\CoreBundle\DependencyInjection\AlchemyCoreExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The API documentation page is rendered server-side and API Platform embeds
 * the whole `api_platform.oauth` block, in clear text, in that page. It
 * carried the admin client secret, which leaked publicly (PS-1524). No oauth
 * block must be configured at all, so nothing sensitive (client secret, client
 * id, Keycloak URL, realm) is ever embedded in the docs. Guards that in every
 * environment.
 */
class AlchemyCoreExtensionOAuthTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function envProvider(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'dev' => ['dev'];
        yield 'test' => ['test'];
    }

    #[DataProvider('envProvider')]
    public function testNoOauthConfigIsEmbeddedInTheDocs(string $env): void
    {
        $config = $this->getPrependedApiPlatformConfig($env);

        self::assertArrayNotHasKey('oauth', $config, 'No OAuth config (client secret, client id, Keycloak URL, realm) must be embedded in the API docs.');
    }

    public function testTheDocsDeclareABearerScheme(): void
    {
        $config = $this->getPrependedApiPlatformConfig('prod');

        self::assertSame([
            'bearer' => [
                'scheme' => 'bearer',
                'bearerFormat' => 'JWT',
            ],
        ], $config['swagger']['http_auth'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPrependedApiPlatformConfig(string $env): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['ApiPlatformBundle' => 'ApiPlatform\\Symfony\\Bundle\\ApiPlatformBundle']);
        $container->setParameter('kernel.environment', $env);

        (new AlchemyCoreExtension())->prepend($container);

        $merged = [];
        foreach ($container->getExtensionConfig('api_platform') as $config) {
            $merged = array_merge($merged, $config);
        }

        self::assertNotEmpty($merged, 'api_platform config should have been prepended.');

        return $merged;
    }
}
