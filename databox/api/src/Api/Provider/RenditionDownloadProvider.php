<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Audit\AuditContext;
use App\Entity\Core\AssetRendition;
use App\Security\FileDownloadTokenManager;
use App\Service\Asset\FileDownloadResponder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /renditions/{id}/download?jwt=: the download link of a rendition, given as its
 * "downloadUrl". Its token is the authorization (403 without a valid one) and tells who
 * downloads: the link is followed by the browser, without access token.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class RenditionDownloadProvider implements ProviderInterface
{
    final public const string OPERATION = 'rendition_download';

    public function __construct(
        private EntityManagerInterface $em,
        private FileDownloadTokenManager $tokenManager,
        private FileDownloadResponder $responder,
        private AuditContext $auditContext,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        /** @var Request $request */
        $request = $context['request'];
        $id = (string) $uriVariables['id'];
        $token = $this->tokenManager->validateRenditionToken($id, FileDownloadTokenManager::getRequestToken($request));

        $rendition = $this->em->find(AssetRendition::class, $id);
        if (!$rendition instanceof AssetRendition) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $definition = $rendition->getDefinition();

        return $this->auditContext->runAsActor($token->actor, AuditContext::SOURCE_API, fn (): Response => $this->responder->respond(
            $request,
            $rendition->getAsset(),
            $rendition->getFile(),
            $rendition->getName(),
            null !== $definition
                ? ['renditions' => [$definition->getId()]]
                : ['renditionNames' => [$rendition->getName()]],
            $token->assetName,
        ));
    }
}
