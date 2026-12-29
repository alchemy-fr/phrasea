<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Security;

use Alchemy\AuthBundle\Client\KeycloakClient;
use Alchemy\AuthBundle\Client\KeycloakUrlGenerator;
use Alchemy\AuthBundle\Http\AuthStateEncoder;
use Alchemy\AuthBundle\Security\Badge\AccessTokenBadge;
use Alchemy\AuthBundle\Security\Badge\RefreshTokenBadge;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

class OAuthAuthorizationAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    private const string CHECK_ROUTE = 'alchemy_auth_oauth_check';

    /**
     * Holds the nonce of the state: an authorization response is only accepted from the browser
     * that asked for it, otherwise anyone could log a visitor in with a code of their own.
     *
     * A cookie of its own, since the session cookie may be SameSite=Strict, thus not sent with
     * the response of an identity provider hosted on another site.
     */
    public const string STATE_COOKIE = 'oauth_state';
    private const int STATE_TTL = 3600;

    public function __construct(
        private readonly KeycloakClient $oauthClient,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly KeycloakUrlGenerator $keycloakUrlGenerator,
        private readonly AuthStateEncoder $authStateEncoder,
        private readonly JwtExtractor $jwtExtractor,
        private readonly string $clientId,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->query->has('code')
            && self::CHECK_ROUTE === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        $code = $request->query->get('code');

        if (empty($code)) {
            throw new CustomUserMessageAuthenticationException('Missing access_token');
        }

        $nonce = $request->cookies->getString(self::STATE_COOKIE);
        $state = $this->decodeState($request);
        if ('' === $nonce || !hash_equals($nonce, (string) ($state['nonce'] ?? ''))) {
            throw new CustomUserMessageAuthenticationException('Invalid state.');
        }

        try {
            [$accessToken, $refreshToken] = $this->oauthClient->getTokenFromAuthorizationCode($code, $this->getRedirectUri());
        } catch (\InvalidArgumentException|ClientExceptionInterface) {
            throw new CustomUserMessageAuthenticationException('Invalid authorization code.');
        }

        $accessTokenBadge = new AccessTokenBadge($accessToken);
        $refreshTokenBadge = new RefreshTokenBadge($refreshToken);

        $token = $this->jwtExtractor->parseJwt($accessToken);
        $user = $this->jwtExtractor->getUserFromToken($token);

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), function () use ($user): JwtUser|JwtOauthClient {
            return $user;
        }), [
            $accessTokenBadge,
            $refreshTokenBadge,
        ]);
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $refreshTokenBadge = $passport->getBadge(RefreshTokenBadge::class);
        /** @var JwtUser $user */
        $user = $passport->getUser();
        $user->setRefreshToken($refreshTokenBadge->getRefreshToken());

        return new PostAuthenticationToken($user, $firewallName, $user->getRoles());
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $state = $this->decodeState($request);

        if (null !== $state) {
            $redirect = self::isLocalPath($state['redirect']) ? $state['redirect'] : '/';

            if ('cross-site' === $request->headers->get('sec-fetch-site')) {
                return new Response(sprintf('<html>
<head>
<meta http-equiv="refresh" content="0;URL=\'%1$s\'"/>
</head>
<body><p>Redirecting to <a href="%1$s">%1$s</a>.</p></body>
</html>', htmlspecialchars($redirect, ENT_QUOTES | ENT_SUBSTITUTE)));
            }

            return new RedirectResponse($redirect);
        }

        if (self::CHECK_ROUTE === $request->attributes->get('_route')) {
            return new RedirectResponse('/');
        }

        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $data = [
            'message' => strtr($exception->getMessageKey(), $exception->getMessageData()),
        ];

        return new JsonResponse($data, Response::HTTP_UNAUTHORIZED);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        $redirectUrl = $request->getRequestUri();
        if ($request->query->get('code')) {
            $redirectUrl = '/';
        }

        // Kept from one authorization to the next while it lasts: several tabs may be waiting for their response.
        $nonce = $request->cookies->getString(self::STATE_COOKIE);
        if (1 !== preg_match('/^[a-f0-9]{32}$/', $nonce)) {
            $nonce = bin2hex(random_bytes(16));
        }
        $state = $this->authStateEncoder->encodeState($redirectUrl, nonce: $nonce);

        $response = new RedirectResponse($this->keycloakUrlGenerator->getAuthorizeUrl(
            $this->clientId,
            $this->getRedirectUri(),
            $state
        ));
        $response->headers->setCookie(Cookie::create(
            self::STATE_COOKIE,
            $nonce,
            time() + self::STATE_TTL,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));

        return $response;
    }

    /**
     * @return array{redirect: string, nonce: ?string}|null
     */
    private function decodeState(Request $request): ?array
    {
        $state = $request->query->get('state');
        if (!is_string($state) || '' === $state) {
            return null;
        }

        try {
            return $this->authStateEncoder->decodeState($state);
        } catch (BadRequestHttpException) {
            return null;
        }
    }

    /**
     * Whether the URL is a path of this host: neither absolute nor relative to the scheme
     * ("//host", "/\host"), which a browser would follow to another site.
     */
    private static function isLocalPath(string $url): bool
    {
        return 1 === preg_match('#^/(?![/\\\\])[^\x00-\x1f\x7f]*$#', $url);
    }

    private function getRedirectUri(): string
    {
        return $this->urlGenerator->generate(self::CHECK_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
