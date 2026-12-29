<?php

declare(strict_types=1);

namespace App\Controller\Integration;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\OneTimeTokenAuthenticator;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Auth\IntegrationAuthStateStore;
use App\Integration\Auth\IntegrationTokenManager;
use App\Integration\IntegrationManager;
use App\Integration\Phrasea\Expose\ExposeIntegration;
use App\Integration\Phrasea\PhraseaClientFactory;
use App\Security\Voter\AbstractVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

#[Route(path: '/integrations', name: 'integration_auth_')]
class IntegrationAuthController extends AbstractController
{
    use SecurityAwareTrait;

    /**
     * Holds the secret of the state, only sent back to the route that receives the code: the
     * code is only accepted from the browser that asked for the authorization, otherwise a user
     * could have the Expose account of another one linked to their own.
     */
    private const string STATE_COOKIE = 'integration_auth_state';

    public function __construct(
        private readonly IntegrationManager $integrationManager,
        private readonly OneTimeTokenAuthenticator $oneTimeTokenAuthenticator,
        private readonly PhraseaClientFactory $clientFactory,
        private readonly IntegrationTokenManager $integrationTokenManager,
        private readonly IntegrationAuthStateStore $stateStore,
    ) {
    }

    #[Route(path: '/{integrationId}/auth', name: 'authorize')]
    public function authorizeAction(string $integrationId, Request $request): Response
    {
        $integration = $this->loadIntegration($integrationId);

        $token = $request->query->getString('token');
        if ('' === $token) {
            throw new BadRequestHttpException('Missing token');
        }
        $user = $this->oneTimeTokenAuthenticator->consumeToken($token);
        // As for listing one's tokens of the integration
        $workspace = $integration->getWorkspace();
        if (!$user instanceof JwtUser
            || (null !== $workspace && !$this->security->isGrantedForUser($user, AbstractVoter::READ, $workspace))
        ) {
            throw new AccessDeniedHttpException('This integration cannot be authorized');
        }

        $options = $this->integrationManager->getIntegrationConfiguration($integration);
        $nonce = bin2hex(random_bytes(16));

        $response = $this->redirect(sprintf(
            '%s/oauth/v2/authorize?client_id=%s&redirect_uri=%s&state=%s',
            $options['baseUrl'],
            urlencode((string) $options['clientId']),
            urlencode($this->getRedirectUri($integrationId)),
            $this->stateStore->create($integration->getId(), $user->getUserIdentifier(), $nonce),
        ));
        $response->headers->setCookie(Cookie::create(
            self::STATE_COOKIE,
            $nonce,
            time() + IntegrationAuthStateStore::TTL,
            $this->getCodePath($integrationId),
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));

        return $response;
    }

    #[Route(path: '/{integrationId}/code', name: 'code')]
    public function codeAction(string $integrationId, Request $request): Response
    {
        $integration = $this->loadIntegration($integrationId);
        $options = $this->integrationManager->getIntegrationConfiguration($integration);

        $code = $request->query->getString('code');
        if ('' === $code) {
            throw new BadRequestHttpException('Missing code');
        }
        // Before any request to the integration: this route is open to anonymous requests
        $userId = $this->stateStore->consume(
            $request->query->getString('state'),
            $integration->getId(),
            $request->cookies->getString(self::STATE_COOKIE),
        ) ?? throw new AccessDeniedHttpException('Invalid state');

        try {
            $data = $this->clientFactory->exchangeAuthorizationCode(
                (string) $options['baseUrl'],
                (string) $options['clientId'],
                $code,
                $this->getRedirectUri($integrationId),
            );
        } catch (HttpClientExceptionInterface $e) {
            throw new BadRequestHttpException('The authorization code was refused', $e);
        }
        $this->integrationTokenManager->persistToken($integration, $data, $userId);

        $response = $this->render('closing_popup.html.twig');
        $response->headers->clearCookie(
            self::STATE_COOKIE,
            $this->getCodePath($integrationId),
            null,
            $request->isSecure(),
            true,
            Cookie::SAMESITE_LAX,
        );

        return $response;
    }

    private function getRedirectUri(string $integrationId): string
    {
        return $this->generateUrl('integration_auth_code', [
            'integrationId' => $integrationId,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private function getCodePath(string $integrationId): string
    {
        return $this->generateUrl('integration_auth_code', [
            'integrationId' => $integrationId,
        ]);
    }

    /**
     * Only the Expose integrations are authorized this way: any other one has no OAuth client to
     * redirect to nor to ask a token.
     */
    private function loadIntegration(string $integrationId): WorkspaceIntegration
    {
        try {
            $integration = $this->integrationManager->loadIntegration($integrationId);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Integration not found', $e);
        }
        if (ExposeIntegration::NAME !== $integration->getIntegration()) {
            throw new NotFoundHttpException('Integration not found');
        }

        return $integration;
    }
}
