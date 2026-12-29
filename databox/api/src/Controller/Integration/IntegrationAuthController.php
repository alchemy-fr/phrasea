<?php

declare(strict_types=1);

namespace App\Controller\Integration;

use Alchemy\AuthBundle\Security\OneTimeTokenAuthenticator;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Auth\IntegrationTokenManager;
use App\Integration\IntegrationManager;
use App\Integration\Phrasea\Expose\ExposeIntegration;
use App\Integration\Phrasea\PhraseaClientFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

#[Route(path: '/integrations', name: 'integration_auth_')]
class IntegrationAuthController extends AbstractController
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly IntegrationManager $integrationManager,
        private readonly OneTimeTokenAuthenticator $oneTimeTokenAuthenticator,
        private readonly PhraseaClientFactory $clientFactory,
        private readonly IntegrationTokenManager $integrationTokenManager,
    ) {
    }

    #[Route(path: '/{integrationId}/auth', name: 'authorize')]
    public function authorizeAction(string $integrationId, Request $request): Response
    {
        $integration = $this->loadIntegration($integrationId);
        $options = $this->integrationManager->getIntegrationConfiguration($integration);

        $redirectUri = $this->generateUrl('integration_auth_code', [
            'integrationId' => $integrationId,
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        $token = $request->query->get('token');
        if (empty($token)) {
            throw new BadRequestHttpException('Missing token in state');
        }

        return $this->redirect(sprintf(
            '%s/oauth/v2/authorize?client_id=%s&redirect_uri=%s&state=%s',
            $options['baseUrl'],
            urlencode((string) $options['clientId']),
            urlencode($redirectUri),
            urlencode((string) $token)
        ));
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
        $token = $request->query->getString('state');
        if ('' === $token) {
            throw new BadRequestHttpException('Missing token');
        }
        // Before any request to the integration: this route is open to anonymous requests
        $user = $this->oneTimeTokenAuthenticator->consumeToken($token);

        $redirectUri = $this->generateUrl('integration_auth_code', [
            'integrationId' => $integrationId,
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $data = $this->clientFactory->exchangeAuthorizationCode(
                (string) $options['baseUrl'],
                (string) $options['clientId'],
                $code,
                $redirectUri,
            );
        } catch (HttpClientExceptionInterface $e) {
            throw new BadRequestHttpException('The authorization code was refused', $e);
        }
        $this->integrationTokenManager->persistToken($integration, $data, $user->getUserIdentifier());

        return $this->render('closing_popup.html.twig');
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
