<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\DependencyInjection;

use Alchemy\CoreBundle\DependencyInjection\AlchemyCoreExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * API Platform embeds the whole `api_platform.oauth` block, in clear text, in
 * the public documentation page: it must never hold a client secret.
 */
class AlchemyCoreExtensionOAuthTest extends TestCase
{
    public function testNoOauthConfigIsEmbeddedInTheDocs(): void
    {
        self::assertArrayNotHasKey('oauth', $this->getPrependedApiPlatformConfig());
    }

    public function testTheDocsDeclareTheAuthorizationHeader(): void
    {
        self::assertSame([
            'bearer' => [
                'name' => 'Authorization',
                'type' => 'header',
            ],
        ], $this->getPrependedApiPlatformConfig()['swagger']['api_keys'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPrependedApiPlatformConfig(): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['ApiPlatformBundle' => 'ApiPlatform\\Symfony\\Bundle\\ApiPlatformBundle']);
        $container->setParameter('kernel.environment', 'prod');

        (new AlchemyCoreExtension())->prepend($container);

        $merged = array_merge(...$container->getExtensionConfig('api_platform'));
        self::assertNotEmpty($merged);

        return $merged;
    }
}
