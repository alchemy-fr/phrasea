<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Automation;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\AbstractUuidOutput;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Api\Model\Output\UserOutput;
use App\Entity\Automation\SavedSearchAutomation;
use Symfony\Component\Serializer\Attribute\Groups;

class SavedSearchAutomationOutput extends AbstractUuidOutput
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;
    use CapabilitiesDTOTrait;

    /**
     * @var array<string, bool>
     */
    #[ApiProperty(jsonSchemaContext: [
        'type' => 'object',
        'properties' => [
            'edit' => 'boolean',
            'delete' => 'boolean',
            'run' => 'boolean',
        ],
    ])]
    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    protected array $capabilities = [];

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $savedSearchId = null;

    /**
     * The workspace the results of the saved search are limited to.
     */
    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $workspaceId = null;

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $name = null;

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public bool $enabled = true;

    /**
     * Cron expression, null when run on demand only.
     */
    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $schedule = null;

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $timezone = null;

    #[ApiProperty(jsonSchemaContext: [
        'type' => 'string',
        'enum' => ['new', 'all'],
    ])]
    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $scope = null;

    /**
     * Maximum number of assets handed to the actions per run.
     */
    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public int $maxAssetsPerRun = SavedSearchAutomation::DEFAULT_MAX_ASSETS_PER_RUN;

    /**
     * Ordered list of {type, config}: the secrets are never output (null + "<field>Set").
     *
     * @var list<array{type: string, config: array<string, mixed>}>
     */
    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public array $actions = [];

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?\DateTimeImmutable $nextRunAt = null;

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?\DateTimeImmutable $lastRunAt = null;

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public ?string $lastRunStatus = null;

    #[Groups([SavedSearchAutomation::GROUP_LIST, SavedSearchAutomation::GROUP_READ])]
    public int $consecutiveFailures = 0;

    #[Groups([SavedSearchAutomation::GROUP_READ])]
    public ?UserOutput $createdBy = null;
}
