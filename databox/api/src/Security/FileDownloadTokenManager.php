<?php

declare(strict_types=1);

namespace App\Security;

use Alchemy\AuthBundle\Security\UriJwtManager;
use App\Audit\AuditContext;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use App\Model\AuditActorTypeEnum;
use App\Service\Asset\FileUrlResolver;
use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The tokens of the download links of the API (see FileDownloadResponder).
 *
 * A link followed by the browser carries no access token: its token is the authorization,
 * as the signed URL of the storage it leads to, and lives as long. It is only handed out
 * to whoever is given the URL of the file.
 *
 * The identifier of a token tells its usage and its object: a token opens neither another
 * file nor a URL of another usage. The token of a rendition or of a file version also
 * tells who downloads (the actor of the audit log) and under which name the asset is known
 * to them; the one of a protected share stands for its password, checked when it was issued.
 */
final readonly class FileDownloadTokenManager
{
    final public const string QUERY_PARAM = 'jwt';

    private const string CLAIM_ACTOR = 'actor';
    private const string CLAIM_ASSET_NAME = 'name';
    private const int ASSET_NAME_MAX_LENGTH = 150;

    public function __construct(
        private UriJwtManager $uriJwtManager,
        private AuditContext $auditContext,
        private FileUrlResolver $fileUrlResolver,
    ) {
    }

    /**
     * The token of the request, null without a usable one.
     */
    public static function getRequestToken(Request $request): ?string
    {
        $jwt = $request->query->all()[self::QUERY_PARAM] ?? null;

        return is_string($jwt) && '' !== $jwt ? $jwt : null;
    }

    public function createRenditionToken(AssetRendition $rendition, ?string $assetName = null): string
    {
        return $this->createActorToken(self::getRenditionIdentifier($rendition->getId()), $assetName);
    }

    /**
     * @throws AccessDeniedHttpException
     */
    public function validateRenditionToken(string $renditionId, ?string $jwt): FileDownloadToken
    {
        return self::readActorToken($this->validate(self::getRenditionIdentifier($renditionId), $jwt));
    }

    public function createFileVersionToken(AssetFileVersion $version, ?string $assetName = null): string
    {
        return $this->createActorToken(self::getFileVersionIdentifier($version->getId()), $assetName);
    }

    /**
     * @throws AccessDeniedHttpException
     */
    public function validateFileVersionToken(string $versionId, ?string $jwt): FileDownloadToken
    {
        return self::readActorToken($this->validate(self::getFileVersionIdentifier($versionId), $jwt));
    }

    public function createShareToken(Share $share, Asset $asset, RenditionDefinition $definition): string
    {
        return $this->uriJwtManager->createToken(
            self::getShareIdentifier($share->getId(), $asset->getId(), $definition->getId()),
            $this->fileUrlResolver->getTtl(),
        );
    }

    public function isShareTokenValid(string $shareId, string $assetId, string $definitionId, ?string $jwt): bool
    {
        try {
            $this->validate(self::getShareIdentifier($shareId, $assetId, $definitionId), $jwt);
        } catch (AccessDeniedHttpException) {
            return false;
        }

        return true;
    }

    private function createActorToken(string $identifier, ?string $assetName): string
    {
        $context = $this->auditContext->resolve();
        $claims = [
            self::CLAIM_ACTOR => [
                'actorType' => $context['actorType'],
                'userId' => $context['userId'],
                'userName' => $context['userName'],
                'impersonatorId' => $context['impersonatorId'],
                'clientId' => $context['clientId'],
            ],
        ];
        if (null !== $assetName && '' !== $assetName) {
            $claims[self::CLAIM_ASSET_NAME] = mb_substr($assetName, 0, self::ASSET_NAME_MAX_LENGTH);
        }

        return $this->uriJwtManager->createToken($identifier, $this->fileUrlResolver->getTtl(), $claims);
    }

    private static function readActorToken(UnencryptedToken $token): FileDownloadToken
    {
        $actor = $token->claims()->get(self::CLAIM_ACTOR);
        if (!is_array($actor) || !is_int($actor['actorType'] ?? null) || null === AuditActorTypeEnum::tryFrom($actor['actorType'])) {
            throw new AccessDeniedHttpException('Invalid token');
        }

        $name = $token->claims()->get(self::CLAIM_ASSET_NAME);

        return new FileDownloadToken([
            'actorType' => $actor['actorType'],
            'userId' => self::getString($actor, 'userId'),
            'userName' => self::getString($actor, 'userName'),
            'impersonatorId' => self::getString($actor, 'impersonatorId'),
            'clientId' => self::getString($actor, 'clientId'),
        ], is_string($name) && '' !== $name ? $name : null);
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function validate(string $identifier, ?string $jwt): UnencryptedToken
    {
        if (null === $jwt || '' === $jwt) {
            throw new AccessDeniedHttpException('Missing token');
        }

        try {
            return $this->uriJwtManager->validateJWT($identifier, $jwt);
        } catch (\InvalidArgumentException|AccessDeniedHttpException $e) {
            throw new AccessDeniedHttpException('Invalid token', $e);
        }
    }

    /**
     * @param array<array-key, mixed> $actor
     */
    private static function getString(array $actor, string $key): ?string
    {
        return is_string($actor[$key] ?? null) ? $actor[$key] : null;
    }

    private static function getRenditionIdentifier(string $renditionId): string
    {
        return 'rendition-download|'.$renditionId;
    }

    private static function getFileVersionIdentifier(string $versionId): string
    {
        return 'file-version-download|'.$versionId;
    }

    private static function getShareIdentifier(string $shareId, string $assetId, string $definitionId): string
    {
        return implode('|', ['share-download', $shareId, $assetId, $definitionId]);
    }
}
