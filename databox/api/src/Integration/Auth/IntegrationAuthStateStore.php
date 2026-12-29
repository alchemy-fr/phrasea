<?php

declare(strict_types=1);

namespace App\Integration\Auth;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The `state` of the authorizations asked to the OAuth server of an integration. It goes through
 * that server, whose URL is set by a workspace editor: it is a value of its own, worth nothing but
 * for the integration it was made for, in the browser that asked for it and once.
 */
final readonly class IntegrationAuthStateStore
{
    public const int TTL = 600;

    private const string CACHE_KEY_PREFIX = 'integration_auth.';

    public function __construct(
        #[Target]
        private CacheItemPoolInterface $oneTimeTokenCache,
    ) {
    }

    /**
     * @param string $browserNonce a secret left in the browser that asks for the authorization
     */
    public function create(string $integrationId, string $userId, string $browserNonce): string
    {
        $state = bin2hex(random_bytes(32));

        $item = $this->oneTimeTokenCache->getItem(self::CACHE_KEY_PREFIX.$state);
        $item->set([
            'integrationId' => $integrationId,
            'userId' => $userId,
            'nonce' => hash('sha256', $browserNonce),
        ]);
        $item->expiresAfter(self::TTL);
        $this->oneTimeTokenCache->save($item);

        return $state;
    }

    /**
     * The ID of the user who asked for the authorization, null when the state is unknown, already
     * used, made for another integration or for another browser.
     */
    public function consume(string $state, string $integrationId, string $browserNonce): ?string
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $state)) {
            return null;
        }

        $key = self::CACHE_KEY_PREFIX.$state;
        $item = $this->oneTimeTokenCache->getItem($key);
        if (!$item->isHit()) {
            return null;
        }
        $this->oneTimeTokenCache->deleteItem($key);

        $data = $item->get();
        if (!is_array($data)
            || $integrationId !== ($data['integrationId'] ?? null)
            || '' === $browserNonce
            || !hash_equals((string) ($data['nonce'] ?? ''), hash('sha256', $browserNonce))
        ) {
            return null;
        }

        return (string) $data['userId'];
    }
}
