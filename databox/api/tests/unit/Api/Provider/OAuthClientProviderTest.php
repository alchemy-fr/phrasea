<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Provider;

use Alchemy\AuthBundle\Client\KeycloakClient;
use Alchemy\AuthBundle\Client\KeycloakUrlGenerator;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Api\Provider\OAuthClientProvider;
use App\Integration\Auth\OAuthRedirectUriMatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class OAuthClientProviderTest extends TestCase
{
    public function testExposeAcceptsTheClientsHavingItsDefaultClientScope(): void
    {
        $provider = new OAuthClientProvider(
            new KeycloakClient(
                new KeycloakClientTestMock(),
                new KeycloakUrlGenerator('https://keycloak.test', null, 'phrasea'),
                new ArrayAdapter(),
                'databox-admin',
                'secret',
            ),
            new OAuthRedirectUriMatcher($this->createStub(UrlGeneratorInterface::class)),
        );
        $target = 'http://localhost/integrations/x/code';
        $client = [
            ...KeycloakClientTestMock::CLIENTS[1],
            'redirectUris' => ['http://localhost/integrations/*'],
        ];

        // Redirecting to the integrations is not enough
        $this->assertFalse($provider->createClient($client, $target)->acceptedByExpose);
        $this->assertFalse($provider->createClient([...$client, 'defaultClientScopes' => null], $target)->acceptedByExpose);
        $this->assertFalse($provider->createClient([...$client, 'optionalClientScopes' => ['expose-api']], $target)->acceptedByExpose);
        $this->assertTrue($provider->createClient([...$client, 'defaultClientScopes' => ['profile', 'expose-api']], $target)->acceptedByExpose);
    }
}
