<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\MessengerBundle\Listener\TerminateStackListener;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Share;
use App\Repository\Core\ShareRepository;
use App\Security\FileDownloadTokenManager;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\FileDownloadResponder;
use App\Service\Asset\FileUrlResolver;
use App\Service\Share\ShareAccessManager;
use App\Service\Share\ShareRenditionUrlGenerator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The permalinks a share link gives to a rendition of one of its assets:
 *
 * - GET /s/{id}/a/{asset}/r/{rendition}?token= redirects to the file, to display it;
 * - GET /s/{id}/a/{asset}/r/{rendition}/download?token= logs the download in the audit log,
 *   then redirects to the file served as an attachment (see FileDownloadResponder).
 *
 * A share protected by a password gives no permalink: only the download answers, to the
 * temporary token ("jwt") handed out with the share once its password is given.
 *
 * The downloads are logged up to a limit by client IP and share; past it, the file is
 * served without a new entry.
 *
 * @implements ProviderInterface<Response>
 */
final class ShareRenditionProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    final public const string DISPLAY_OPERATION = 'share_public_rendition';
    final public const string DOWNLOAD_OPERATION = 'share_public_rendition_download';

    public function __construct(
        private readonly FileUrlResolver $fileUrlResolver,
        private readonly ShareRepository $shareRepository,
        private readonly TerminateStackListener $terminateStackListener,
        private readonly AssetNameResolver $assetNameResolver,
        private string $matomoSiteId,
        #[Autowire(env: 'MATOMO_URL')]
        private string $matomoUrl,
        private readonly LoggerInterface $logger,
        private readonly ShareRenditionUrlGenerator $renditionUrlGenerator,
        private readonly FileDownloadTokenManager $downloadTokenManager,
        private readonly FileDownloadResponder $downloadResponder,
        #[Autowire(service: 'limiter.share_download_log')]
        private readonly RateLimiterFactoryInterface $downloadLogLimiter,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object
    {
        /** @var Request $request */
        $request = $context['request'];
        $download = self::DOWNLOAD_OPERATION === $operation->getName();
        $assetId = (string) $uriVariables['asset'];
        $defId = (string) $uriVariables['rendition'];

        $item = $this->shareRepository->find((string) $uriVariables['id']);
        if (!$item instanceof Share) {
            return $this->createNotFoundResponse();
        }

        if ($item->getHasPassword()) {
            // A share protected by a password gives no permalink, whoever asks
            if (!$download
                || !ShareAccessManager::isActive($item)
                || !$this->downloadTokenManager->isShareTokenValid($item->getId(), $assetId, $defId, FileDownloadTokenManager::getRequestToken($request))) {
                return $this->createNotFoundResponse();
            }
        } elseif (!$this->security->isGranted(AbstractVoter::READ, $item)) {
            return $this->createNotFoundResponse();
        }

        // Same rules as the share's alternateUrls (see ShareReadProvider)
        $rendition = $this->renditionUrlGenerator->findSharedRendition($item, $assetId, $defId);
        if (null === $rendition) {
            return $this->createNotFoundResponse();
        }
        $asset = $rendition->getAsset();
        $file = $rendition->getFile();

        if ($download) {
            $response = $this->downloadResponder->respond(
                $request,
                $asset,
                $file,
                $rendition->getName(),
                [
                    'renditions' => [$defId],
                    'shareId' => $item->getId(),
                ],
                // A HEAD request is never logged: it does not count
                log: !$request->isMethod(Request::METHOD_HEAD) && $this->downloadLogLimiter
                    ->create(self::getDownloadLogLimiterKey($request->getClientIp(), $item->getId()))
                    ->consume()
                    ->isAccepted(),
            );
            if (!$response->isSuccessful() && !$response->isRedirection()) {
                return $response;
            }
        } else {
            $url = $this->fileUrlResolver->resolveUrl($file);
            if (null === $url) {
                return $this->createNotFoundResponse();
            }
            $response = new RedirectResponse($url);
        }

        // Only the page of a protected share is shared: nothing is tracked for it
        if (!$item->getHasPassword()) {
            $this->trackContentImpression($asset);
        }

        return $response;
    }

    public static function getDownloadLogLimiterKey(?string $clientIp, string $shareId): string
    {
        return ($clientIp ?? '').'|'.$shareId;
    }

    /**
     * Tracking is optional (no MATOMO_URL on a stack without Matomo) and
     * its failure must never break the share itself.
     */
    private function trackContentImpression(Asset $asset): void
    {
        if ('' === trim($this->matomoUrl)) {
            return;
        }

        $matomoTracker = new \MatomoTracker((int) $this->matomoSiteId, $this->matomoUrl);
        $trackingId = $asset->getResolvedTrackingId();
        $name = $this->assetNameResolver->resolveNameAsString($asset);

        $this->terminateStackListener->addCallback(function () use ($matomoTracker, $name, $trackingId): void {
            try {
                $matomoTracker->doTrackContentImpression($name, $trackingId);
            } catch (\Throwable $e) {
                $this->logger->error('Matomo content impression tracking failed', [
                    'exception' => $e,
                ]);
            }
        });
    }

    private function createNotFoundResponse(): Response
    {
        return new Response('', Response::HTTP_NOT_FOUND);
    }
}
