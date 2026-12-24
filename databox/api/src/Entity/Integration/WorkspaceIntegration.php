<?php

declare(strict_types=1);

namespace App\Entity\Integration;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\TrackBundle\LoggableChangeSetInterface;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Model\Input\WorkspaceIntegrationInput;
use App\Api\Model\Output\WorkspaceIntegrationOutput;
use App\Api\Processor\DuplicateWorkspaceIntegrationProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Provider\WorkspaceIntegrationCollectionProvider;
use App\Audit\AuditableInterface;
use App\Entity\Core\Workspace;
use App\Entity\Traits\ErrorDisableInterface;
use App\Entity\Traits\ErrorDisableTrait;
use App\Entity\Traits\NullableWorkspaceTrait;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\WithOwnerIdInterface;
use App\Integration\Exception\CircularReferenceException;
use App\Security\Voter\AbstractVoter;
use App\Validator\ValidIntegrationOptionsConstraint;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[ApiResource(
    shortName: 'integration',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(security: 'is_granted("EDIT", object)', processor: InputMapperProcessor::class),
        new Post(
            uriTemplate: '/integrations/{id}/duplicate',
            throwOnNotFound: true,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: false,
            processor: DuplicateWorkspaceIntegrationProcessor::class,
            name: 'duplicate_integration',
        ),
        new GetCollection(
            parameters: [
                'workspace' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'workspace',
                ),
                'workspace[]' => new QueryParameter(property: 'workspace', openApi: false),
                'enabled' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    castToNativeType: true,
                    castToArray: false,
                ),
                'global' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Integrations of no workspace (ignored with "workspace")',
                    castToNativeType: true,
                    castToArray: false,
                ),
                'context' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Integrations supporting this context',
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            validationContext: ['Default', 'create'],
            processor: InputMapperProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [WorkspaceIntegration::GROUP_LIST],
    ],
    input: WorkspaceIntegrationInput::class,
    output: WorkspaceIntegrationOutput::class,
    provider: WorkspaceIntegrationCollectionProvider::class,
)]
#[ORM\Table]
#[ORM\UniqueConstraint(name: 'uniq_integration_key', columns: ['workspace_id', 'name', 'integration'])]
#[ORM\Entity]
// As the SQL constraint: instance-wide and unnamed integrations are not compared
#[UniqueEntity(fields: ['workspace', 'name', 'integration'], errorPath: 'name')]
#[ValidIntegrationOptionsConstraint]
class WorkspaceIntegration extends AbstractUuidEntity implements AuditableInterface, \Stringable, ErrorDisableInterface, WithOwnerIdInterface, LoggableChangeSetInterface, AclObjectInterface
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use OwnerIdTrait;
    use NullableWorkspaceTrait;
    use ErrorDisableTrait;
    final public const int OBJECT_INDEX = 10;
    final public const string OBJECT_TYPE = 'integration';

    final public const string GROUP_READ = 'wi:read';
    final public const string GROUP_LIST = 'wi:index';

    #[ORM\ManyToOne(targetEntity: Workspace::class)]
    #[ORM\JoinColumn(nullable: true)]
    protected ?Workspace $workspace = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    #[Assert\NotNull]
    private ?bool $public = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: false)]
    #[Assert\NotNull]
    private ?string $integration = null;

    /**
     * @var Collection<int, WorkspaceIntegration>|null
     */
    #[ORM\ManyToMany(targetEntity: WorkspaceIntegration::class)]
    private ?Collection $needs = null;

    #[ORM\Column(type: Types::STRING, length: 2048, nullable: true)]
    private ?string $if = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $enabled = true;

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(security: 'is_granted("'.AbstractVoter::EDIT.'", object.workspace)')]
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $config = [];

    /**
     * @var Collection<int, IntegrationData>
     */
    #[ORM\OneToMany(mappedBy: 'integration', targetEntity: IntegrationData::class, cascade: ['remove'])]
    private Collection $data;

    /**
     * @var Collection<int, IntegrationToken>
     */
    #[ORM\OneToMany(mappedBy: 'integration', targetEntity: IntegrationToken::class, cascade: ['remove'])]
    private Collection $tokens;

    private ?string $optionsYaml = null;

    public function __construct()
    {
        parent::__construct();
        $this->needs = new ArrayCollection();
        $this->data = new ArrayCollection();
        $this->tokens = new ArrayCollection();
    }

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

    public function getConfigYaml(): string
    {
        if (null !== $this->optionsYaml) {
            return $this->optionsYaml;
        }

        return Yaml::dump($this->config, 10);
    }

    public function setConfigYaml(string $options): void
    {
        $this->optionsYaml = $options;
        try {
            $this->config = Yaml::parse($options);
        } catch (ParseException) {
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        if (!$this->enabled && $enabled) {
            $this->clearErrors();
        }

        $this->enabled = $enabled;
    }

    public function getThis(): self
    {
        return $this;
    }

    /**
     * @return Collection<int, IntegrationData>
     */
    public function getData(): Collection
    {
        return $this->data;
    }

    /**
     * @return Collection<int, IntegrationToken>
     */
    public function getTokens(): Collection
    {
        return $this->tokens;
    }

    /**
     * @return Collection<int, WorkspaceIntegration>
     */
    public function getNeeds(): Collection
    {
        return $this->needs;
    }

    public function addNeed(WorkspaceIntegration $need): void
    {
        $this->needs->add($need);
    }

    public function removeNeed(WorkspaceIntegration $need): void
    {
        if ($this->needs->contains($need)) {
            $this->needs->removeElement($need);
        }
    }

    #[Assert\Callback]
    public function validateNeeds(ExecutionContextInterface $context, mixed $payload): void
    {
        foreach ($this->needs as $need) {
            if ($need === $this) {
                $context
                    ->buildViolation('Cannot reference itself')
                    ->atPath('needs')
                    ->addViolation();

                return;
            }
        }

        try {
            $this->detectCircularNeed([]);
        } catch (CircularReferenceException) {
            $context
                ->buildViolation('Circular Needs detected')
                ->atPath('needs')
                ->addViolation();
        }
    }

    /**
     * @param list<string> $branch
     */
    public function detectCircularNeed(array $branch): void
    {
        foreach ($this->needs as $need) {
            if (in_array($need->getId(), $branch, true)) {
                throw new CircularReferenceException();
            }
            $b = $branch;
            $b[] = $need->getId();
            $need->detectCircularNeed($b);
        }
    }

    public function getIf(): ?string
    {
        return $this->if;
    }

    public function setIf(?string $if): void
    {
        $this->if = $if;
    }

    public function disableAfterErrors(): void
    {
        $this->enabled = false;
    }

    public function getPublic(): ?bool
    {
        return $this->public;
    }

    public function setPublic(?bool $public): void
    {
        $this->public = $public;
    }

    public function __toString(): string
    {
        // The name, or the integration type when it has none
        $label = $this->name ?: (string) $this->getIntegration();
        if ($this->workspace) {
            return sprintf('%s - %s', $this->workspace->getName(), $label);
        }

        return $label;
    }

    public function getAclOwnerId(): string
    {
        return $this->ownerId;
    }
}
