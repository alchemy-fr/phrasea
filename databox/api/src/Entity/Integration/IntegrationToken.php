<?php

declare(strict_types=1);

namespace App\Entity\Integration;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use App\Api\Provider\IntegrationTokenDataProvider;
use App\Security\Voter\AbstractVoter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'integration-token',
    operations: [
        new Get(security: 'is_granted("'.AbstractVoter::READ.'", object)'),
        new Delete(security: 'is_granted("'.AbstractVoter::DELETE.'", object)'),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_LIST],
    ],
)]
#[ApiResource(
    uriTemplate: '/integrations/{integrationId}/tokens',
    shortName: 'integration-token',
    operations: [
        new GetCollection(
            provider: IntegrationTokenDataProvider::class,
        ),
    ],
    uriVariables: [
        'integrationId' => new Link(
            toProperty: 'integration',
            fromClass: WorkspaceIntegration::class
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_LIST],
    ],
)]
#[ORM\Entity]
#[ORM\Index(columns: ['integration_id', 'user_id'], name: 'user_token')]
#[ORM\Index(columns: ['has_refresh_token', 'expires_at'], name: 'renewable_token')]
class IntegrationToken extends AbstractUuidEntity
{
    use CreatedAtTrait;
    final public const string GROUP_LIST = 'int-token:i';

    #[ORM\ManyToOne(targetEntity: WorkspaceIntegration::class, inversedBy: 'tokens')]
    #[ORM\JoinColumn(nullable: false)]
    private ?WorkspaceIntegration $integration = null;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    private ?string $userId = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private ?array $token = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    private bool $hasRefreshToken = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: false)]
    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    private ?\DateTimeImmutable $expiresAt = null;

    public function getIntegration(): ?WorkspaceIntegration
    {
        return $this->integration;
    }

    public function setIntegration(?WorkspaceIntegration $integration): void
    {
        $this->integration = $integration;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getToken(): ?array
    {
        return $this->token;
    }

    /**
     * @param array<string, mixed>|null $token
     */
    public function setToken(?array $token): void
    {
        $this->token = $token;
        $this->hasRefreshToken = !empty($token['refresh_token']);
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function setUserId(?string $userId): void
    {
        $this->userId = $userId;
    }

    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    public function isExpired(): bool
    {
        return $this->expiresAt < new \DateTimeImmutable();
    }

    public function hasRefreshToken(): bool
    {
        return $this->hasRefreshToken;
    }

    public function isAccessTokenExpired(): bool
    {
        return isset($this->token['expires_at']) && $this->token['expires_at'] < time();
    }

    /**
     * Whether the refresh token itself (expiresAt) expires within $seconds.
     */
    public function isRefreshTokenExpiringWithin(int $seconds): bool
    {
        return $this->expiresAt < new \DateTimeImmutable()->modify(sprintf('+%d seconds', $seconds));
    }
}
