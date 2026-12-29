<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Http;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class AuthStateEncoder
{
    /**
     * @param string|null $nonce value only known to the browser that starts the authorization, which binds the state to it
     */
    public function encodeState(string $redirectUri, ?string $clientId = null, ?bool $internal = null, ?string $nonce = null): string
    {
        $params = [
            'r' => $redirectUri,
        ];

        if (null !== $nonce) {
            $params['n'] = $nonce;
        }

        if (null !== $clientId) {
            $params['c'] = $clientId;
        }
        if ($internal) {
            $params['d'] = '1';
        }

        return base64_encode(http_build_query($params));
    }

    public function decodeState(string $state): ?array
    {
        if (empty($state)) {
            throw new BadRequestHttpException('Empty state');
        }

        parse_str((string) base64_decode($state), $params);

        if (!is_string($params['r'] ?? null)) {
            throw new BadRequestHttpException('Invalid state');
        }

        return [
            'internal' => $params['d'] ?? false,
            'redirect' => $params['r'],
            'clientId' => $params['c'] ?? null,
            'nonce' => is_string($params['n'] ?? null) ? $params['n'] : null,
        ];
    }
}
