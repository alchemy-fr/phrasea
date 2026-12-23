<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Security;

use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\CannotDecodeContent;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\InvalidTokenStructure;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class UriJwtManager
{
    // HS256 needs a 256-bit key.
    private const int MIN_KEY_LENGTH = 32;

    public function __construct(
        #[Autowire(env: 'APP_SECRET')]
        private string $signingKey,
        #[Autowire(param: 'alchemy_core.app_url')]
        private string $baseUri,
        #[Autowire(env: 'int:URI_JWT_TTL')]
        private int $ttl,
    ) {
    }

    public function createToken(string $identifier, ?int $ttl = null, array $extraClaims = []): string
    {
        $config = $this->getConfig();
        $builder = $config->builder()
            ->identifiedBy($identifier)
            ->issuedBy($this->baseUri)
            ->issuedAt(new \DateTimeImmutable())
            ->expiresAt((new \DateTimeImmutable())->setTimestamp(time() + ($ttl ?? $this->ttl)));

        foreach ($extraClaims as $name => $value) {
            $builder = $builder->withClaim($name, $value);
        }

        $token = $builder->getToken($config->signer(), $config->signingKey());

        return $token->toString();
    }

    public function signUri(string $uri, ?int $ttl = null, array $extraClaims = []): string
    {
        $token = $this->createToken($uri, $ttl, $extraClaims);

        return implode('', [
            $uri,
            !str_contains($uri, '?') ? '?' : '&',
            'jwt=',
            $token,
        ]);
    }

    public function validateUri(string $uri, string $jwt): void
    {
        $this->validateUriToken($uri, $jwt);
    }

    /**
     * Same as validateUri(), returning the token to read the extra claims it was signed with.
     */
    public function validateUriToken(string $uri, string $jwt): UnencryptedToken
    {
        return $this->validateJWT(preg_replace('#([&?])jwt=.+$#', '', $uri), $jwt);
    }

    public function validateJWT(string $identifier, string $jwt, array $extraConstraints = []): UnencryptedToken
    {
        $config = $this->getConfig();

        try {
            $token = $config->parser()->parse($jwt);
        } catch (InvalidTokenStructure|CannotDecodeContent $e) {
            // A truncated or hand-crafted token is a rejected request, not a server error.
            throw new AccessDeniedHttpException('Invalid JWT', $e);
        }
        assert($token instanceof UnencryptedToken);

        $config = $config->withValidationConstraints(
            new Constraint\SignedWith($config->signer(), $config->verificationKey()),
            new Constraint\LooseValidAt(
                new SystemClock(new \DateTimeZone('UTC')),
                new \DateInterval('PT30S')
            ),
            new Constraint\IdentifiedBy($identifier),
            new Constraint\IssuedBy($this->baseUri),
            ...$extraConstraints,
        );

        $constraints = $config->validationConstraints();

        if (!$config->validator()->validate($token, ...$constraints)) {
            throw new AccessDeniedHttpException('Invalid JWT');
        }

        return $token;
    }

    private function getConfig(): Configuration
    {
        if (strlen($this->signingKey) < self::MIN_KEY_LENGTH) {
            throw new \LogicException(sprintf('APP_SECRET is %d characters long: signing the URLs with HMAC SHA-256 requires at least %d (256 bits). Generate one with "openssl rand -hex 32".', strlen($this->signingKey), self::MIN_KEY_LENGTH));
        }

        return Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText($this->signingKey)
        );
    }
}
