<?php

declare(strict_types=1);

namespace App\Integration\Phrasea;

use App\Entity\Integration\IntegrationToken;
use App\Integration\Auth\IntegrationTokenManager;
use App\Integration\IntegrationPrivateOrigins;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class PhraseaClientFactory
{
    public function __construct(
        private HttpClientInterface $client,
        private IntegrationTokenManager $integrationTokenManager,
        private IntegrationPrivateOrigins $privateOrigins,
    ) {
    }

    public function create(string $baseUrl, string $clientId, IntegrationToken $integrationToken): HttpClientInterface
    {
        $client = $this->privateOrigins->getClient($this->client, $baseUrl)->withOptions([
            'base_uri' => $baseUrl,
        ]);

        $accessToken = $this->integrationTokenManager->getAccessToken(
            $integrationToken,
            $this->createTokenRenewer($baseUrl, $clientId),
        );

        return $client->withOptions([
            'headers' => [
                'Authorization' => 'Bearer '.$accessToken,
            ],
        ]);
    }

    /**
     * @return \Closure(string $refreshToken): array<string, mixed>
     */
    public function createTokenRenewer(string $baseUrl, string $clientId): \Closure
    {
        return fn (string $refreshToken): array => $this->requestToken($baseUrl, [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Exchanges the code of an authorization for the token set of the user.
     *
     * @return array<string, mixed>
     */
    public function exchangeAuthorizationCode(string $baseUrl, string $clientId, string $code, string $redirectUri): array
    {
        return $this->requestToken($baseUrl, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);
    }

    /**
     * @param array<string, string> $body
     *
     * @return array<string, mixed>
     */
    private function requestToken(string $baseUrl, array $body): array
    {
        return $this->privateOrigins->getClient($this->client, $baseUrl)->request('POST', rtrim($baseUrl, '/').'/oauth/v2/token', [
            'body' => $body,
            // A token endpoint answers by itself: the base URL is set by a workspace editor,
            // who must not send this request anywhere else
            'max_redirects' => 0,
        ])->toArray();
    }
}
