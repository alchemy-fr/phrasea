<?php

declare(strict_types=1);

namespace App\Service\Asset;

use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Model\AuditLogActionEnum;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Log\AuditLogManager;
use App\Util\UrlPattern;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers a download link of the API: logs the download of the asset in the audit log, then
 * redirects to the file, served as an attachment under a readable name.
 *
 * A client asking for JSON (`Accept: application/json`) gets the URL of the file in a
 * `{"url": …}` instead of the redirection, to fetch the file itself.
 */
final readonly class FileDownloadResponder
{
    private const string DEFAULT_ASSET_NAME = 'asset';

    public function __construct(
        private FileUrlResolver $fileUrlResolver,
        private AssetNameResolver $assetNameResolver,
        private AuditLogManager $auditLogManager,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Whether the content of the file is served (same rules as its URL in FileOutputMapper).
     *
     * @phpstan-assert-if-true File $file
     */
    public static function isServed(?File $file): bool
    {
        return null !== $file
            && $file->isPathPublic()
            && !$file->isContentRejected()
            && (File::STORAGE_URL !== $file->getStorage() || UrlPattern::isHttpUrl((string) $file->getPath()));
    }

    /**
     * @param Asset                $asset     the asset owning the file, whose download is logged
     * @param string               $label     what the file is to the asset: the name of its rendition or of its version
     * @param array<string, mixed> $data      the data of the audit log entry
     * @param string|null          $assetName the name of the asset, when the one the current user may see is not the one to use
     * @param bool                 $log       false to serve the file without logging its download
     */
    public function respond(Request $request, Asset $asset, ?File $file, string $label, array $data, ?string $assetName = null, bool $log = true): Response
    {
        if (!self::isServed($file)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $url = $this->fileUrlResolver->resolveDownloadUrl($file, self::getFileName(
            $assetName ?? $this->assetNameResolver->resolveNameAsString($asset),
            $label,
            $file,
        ));
        if (null === $url) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // A HEAD request downloads nothing
        if ($log && !$request->isMethod(Request::METHOD_HEAD)) {
            $this->auditLogManager->log(AuditLogActionEnum::AssetDownloaded, $asset, $data);
            $this->em->flush();
        }

        $headers = ['Cache-Control' => 'no-store'];
        if (self::isJsonAsked($request)) {
            return new JsonResponse(['url' => $url], Response::HTTP_OK, $headers);
        }

        return new RedirectResponse($url, Response::HTTP_FOUND, $headers);
    }

    /**
     * Read from the Accept header: the request format is the one API Platform negotiated,
     * JSON-LD for a client accepting anything, as a browser downloading a file does.
     */
    private static function isJsonAsked(Request $request): bool
    {
        foreach ($request->getAcceptableContentTypes() as $mimeType) {
            if (null !== $format = $request->getFormat($mimeType)) {
                return in_array($format, ['json', 'jsonld'], true);
            }
        }

        return false;
    }

    /**
     * "<asset name without its extension> - <label>.<extension of the file>".
     */
    public static function getFileName(?string $assetName, string $label, File $file): string
    {
        $base = trim((string) preg_replace('/\.[a-z0-9]{1,5}$/i', '', trim($assetName ?? '')));
        $name = sprintf('%s - %s', '' !== $base ? $base : self::DEFAULT_ASSET_NAME, $label);
        // Characters refused in the file names of some systems
        $name = trim((string) preg_replace('#[\\\\/:*?"<>|\x00-\x1F]+#', '_', $name));

        $extension = $file->getExtension();
        if (null === $extension && File::STORAGE_S3_MAIN === $file->getStorage()) {
            $extension = pathinfo((string) $file->getPath(), PATHINFO_EXTENSION);
        }

        return null !== $extension && '' !== $extension ? $name.'.'.$extension : $name;
    }
}
