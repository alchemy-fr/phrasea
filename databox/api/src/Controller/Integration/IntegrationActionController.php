<?php

declare(strict_types=1);

namespace App\Controller\Integration;

use App\Integration\IntegrationManager;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class IntegrationActionController extends AbstractController
{
    #[Route(path: '/integrations/{integrationId}/actions/{action}', name: 'integration_action', methods: ['POST'])]
    public function integrationAction(
        string $integrationId,
        string $action,
        Request $request,
        IntegrationManager $integrationManager,
    ): Response {
        if (!Uuid::isValid($integrationId)) {
            throw new NotFoundHttpException('Integration not found');
        }
        try {
            $wsIntegration = $integrationManager->loadIntegration($integrationId);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Integration not found', $e);
        }

        return $integrationManager->handleAction($wsIntegration, $action, $request);
    }
}
