<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Controller;

use Alchemy\AuthBundle\Client\KeycloakUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[Route(path: '/oauth/v2', name: 'oauth_proxy_')]
class OAuthProxyController extends AbstractController
{
    public function __construct(
        #[Target]
        private HttpClientInterface $keycloakClient,
        private KeycloakUrlGenerator $urlGenerator,
    ) {
    }

    #[Route(path: '/token', name: 'token', methods: ['POST'])]
    public function tokenAction(Request $request): Response
    {
        $response = $this->keycloakClient->request('POST', $this->urlGenerator->getTokenUrl(), [
            'body' => $request->request->all(),
        ]);

        assert($response instanceof ResponseInterface);

        return new Response($response->getContent(false), $response->getStatusCode(), $response->getHeaders(false));
    }

    /**
     * The authorization request parameters forwarded to Keycloak besides the client, the redirect URI
     * and the state: a native client only knowing the API (the desktop app) signs in with PKCE.
     */
    private const array FORWARDED_AUTHORIZE_PARAMS = [
        'scope',
        'nonce',
        'code_challenge',
        'code_challenge_method',
    ];

    #[Route(path: '/authorize', name: 'authorize', methods: ['GET'])]
    public function authorizeAction(Request $request): Response
    {
        $extraParams = [];
        foreach (self::FORWARDED_AUTHORIZE_PARAMS as $name) {
            $value = $request->query->get($name);
            if (null !== $value && '' !== $value) {
                $extraParams[$name] = $value;
            }
        }

        return $this->redirect($this->urlGenerator->getAuthorizeUrl(
            $request->query->get('client_id', ''),
            $request->query->get('redirect_uri', ''),
            $request->query->get('state', ''),
            $extraParams,
        ));
    }
}
