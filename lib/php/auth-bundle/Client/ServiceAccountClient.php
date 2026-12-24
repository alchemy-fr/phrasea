<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Client;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class ServiceAccountClient
{
    private const string ACCESS_TOKEN_CACHE_KEY = 'admin_access_token';

    public function __construct(
        private readonly KeycloakClient $serviceClient,
        #[Target]
        private readonly CacheInterface $keycloakRealmCache,
    ) {
    }

    private function getAccessToken(): string
    {
        return $this->keycloakRealmCache->get(self::ACCESS_TOKEN_CACHE_KEY, function (ItemInterface $item): string {
            $data = $this->serviceClient->getClientCredentialAccessToken();

            $item->expiresAfter($data['expires_in'] - 2);

            return $data['access_token'];
        });
    }

    private function invalidateAccessToken(): void
    {
        $this->keycloakRealmCache->delete(self::ACCESS_TOKEN_CACHE_KEY);
    }

    /**
     * Runs the callback with the token of the service account. A token refused by Keycloak (401 or
     * 403, whether the HTTP client or KeycloakClient reports it) is dropped and asked again, once.
     */
    public function executeWithAccessToken(callable $callback, int $retryCount = 0): mixed
    {
        try {
            return $callback($this->getAccessToken());
        } catch (ClientException|HttpExceptionInterface $e) {
            $statusCode = $e instanceof ClientException ? $e->getResponse()->getStatusCode() : $e->getStatusCode();
            if ($retryCount < 1 && in_array($statusCode, [401, 403], true)) {
                $this->invalidateAccessToken();

                return $this->executeWithAccessToken($callback, $retryCount + 1);
            }

            throw $e;
        }
    }
}
