<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\IntegrationToken;
use App\Entity\Integration\WorkspaceIntegration;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\MaxDepth;

class WorkspaceIntegrationOutput extends AbstractUuidOutput
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;
    use CapabilitiesDTOTrait;

    /**
     * @var array<string, bool>
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    protected array $capabilities = [];

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    private ?string $name = null;

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?bool $public = null;

    /**
     * @phpstan-var Workspace|null
     */
    #[MaxDepth(1)]
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public $workspace;

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    private ?string $integration = null;

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?string $integrationName = null;

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?string $configYaml = null;

    /**
     * The stored configuration, as configYaml but structured.
     *
     * @var array<string, mixed>|null
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?array $configValues = null;

    /**
     * @var list<array{label: string, description: string, value: string}>|null
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?array $configInfo = null;

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    private bool $enabled = true;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?array $lastErrors = null;

    /**
     * @phpstan-var IntegrationToken[]|null
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    private ?array $tokens = null;

    /**
     * @var list<string>|null
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?array $needs = null;

    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    public ?string $if = null;

    /**
     * @var IntegrationData[]
     *
     * @phpstan-var list<IntegrationData>
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    private array $data = [];

    /**
     * Client options.
     *
     * @var array<string, mixed>
     */
    #[Groups([WorkspaceIntegration::GROUP_LIST])]
    private array $config = [];

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getIntegration(): ?string
    {
        return $this->integration;
    }

    public function setIntegration(?string $integration): void
    {
        $this->integration = $integration;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    /**
     * @phpstan-return list<IntegrationData>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @phpstan-param list<IntegrationData> $data
     */
    public function setData(array $data): void
    {
        $this->data = $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    /**
     * @phpstan-return IntegrationToken[]|null
     */
    public function getTokens(): ?array
    {
        return $this->tokens;
    }

    /**
     * @phpstan-param IntegrationToken[]|null $tokens
     */
    public function setTokens(?array $tokens): void
    {
        $this->tokens = $tokens;
    }
}
