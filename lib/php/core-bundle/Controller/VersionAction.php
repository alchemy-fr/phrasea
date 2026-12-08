<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Controller;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The application serving it (alchemy_core.app_name), the version of the image
 * (PHRASEA_VERSION, set by the CI at build time: the tag name for a release) and
 * its commit. Public: read by the dashboard, and by the Databox integrations to
 * check that the URL they are given is the API of the expected application.
 */
#[AsController]
final readonly class VersionAction
{
    public function __construct(
        #[Autowire(param: 'alchemy_core.app_name')]
        private string $app,
        #[Autowire(param: 'alchemy_core.version')]
        private string $version,
        #[Autowire(param: 'alchemy_core.commit')]
        private string $commit,
    ) {
    }

    #[Route(path: '/_health/version', name: 'alchemy_core_version', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $response = new JsonResponse([
            'app' => $this->app,
            'version' => $this->version,
            'commit' => '' !== $this->commit ? $this->commit : null,
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
