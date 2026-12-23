<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Audit\AuditContext;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetFileVersion;
use App\Security\FileDownloadTokenManager;
use App\Service\Asset\FileDownloadResponder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /asset-file-versions/{id}/download?jwt=: the download link of a previous version of
 * a source file, given as its "downloadUrl" (see RenditionDownloadProvider).
 *
 * @implements ProviderInterface<Response>
 */
final readonly class AssetFileVersionDownloadProvider implements ProviderInterface
{
    final public const string OPERATION = 'asset_file_version_download';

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
        $token = $this->tokenManager->validateFileVersionToken($id, FileDownloadTokenManager::getRequestToken($request));

        $version = $this->em->find(AssetFileVersion::class, $id);
        $asset = $version?->getAsset();
        if (!$version instanceof AssetFileVersion || !$asset instanceof Asset) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return $this->auditContext->runAsActor($token->actor, AuditContext::SOURCE_API, fn (): Response => $this->responder->respond(
            $request,
            $asset,
            $version->getFile(),
            $version->getName(),
            [
                'fileVersion' => [
                    'id' => $version->getId(),
                    'name' => $version->getName(),
                ],
            ],
            $token->assetName,
        ));
    }
}
