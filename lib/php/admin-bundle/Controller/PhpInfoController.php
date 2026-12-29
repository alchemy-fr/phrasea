<?php

declare(strict_types=1);

namespace Alchemy\AdminBundle\Controller;

use Alchemy\AuthBundle\Security\JwtUser;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * PHP build, configuration and modules of the API container.
 *
 * The environment and the request variables are never printed: they hold the credentials
 * of the application (database, storage, queues, OAuth client secrets).
 */
#[AdminRoute(path: '/php-info', name: 'phpinfo')]
#[IsGranted(JwtUser::ROLE_TECH)]
final class PhpInfoController extends AbstractController
{
    public const string ROUTE_NAME = 'easyadmin_phpinfo';

    public function __invoke(): Response
    {
        ob_start();
        phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES);
        $content = (string) ob_get_clean();

        return new Response($content);
    }
}
