<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;

/**
 * `/oauth/v2/authorize` redirects to Keycloak with the parameters a native client needs (PKCE, scope).
 */
class OAuthProxyTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testThePkceParametersAreForwarded(): void
    {
        $response = static::createClient()->request('GET', '/oauth/v2/authorize?'.http_build_query([
            'client_id' => 'databox-desktop',
            'redirect_uri' => 'http://127.0.0.1:53123/callback',
            'state' => 's1',
            'scope' => 'openid profile',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
            'prompt' => 'none',
        ]));

        $this->assertResponseStatusCodeSame(302);
        $location = $response->getHeaders(false)['location'][0] ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringEndsWith('/protocol/openid-connect/auth', (string) parse_url($location, PHP_URL_PATH));
        $this->assertSame([
            'client_id' => 'databox-desktop',
            'response_type' => 'code',
            'redirect_uri' => 'http://127.0.0.1:53123/callback',
            'state' => 's1',
            'scope' => 'openid profile',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
        ], $query);
    }
}
