<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\TrackBundle\LoggableChangeSetInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Model\Input\AttributePolicyInput;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Provider\AttributePolicyCollectionProvider;
use App\Audit\AuditableInterface;
use App\Entity\Traits\WorkspaceTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'attribute-policy',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(security: 'is_granted("EDIT", object)', processor: InputMapperProcessor::class),
        new GetCollection(
            parameters: [
                'workspaceId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Workspace ID (mandatory)',
                    castToArray: false,
                ),
            ],
        ),
        new Post(extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'], processor: InputMapperProcessor::class),
    ],
    normalizationContext: [
        'groups' => [AttributePolicy::GROUP_LIST],
    ],
    input: AttributePolicyInput::class,
    security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
    provider: AttributePolicyCollectionProvider::class,
)]
#[ORM\Table]
#[ORM\UniqueConstraint(name: 'uniq_policy_ws_name', columns: ['workspace_id', 'name'])]
#[ORM\UniqueConstraint(name: 'uniq_policy_ws_key', columns: ['workspace_id', 'key'])]
#[ORM\Entity]
#[UniqueEntity(
    fields: ['workspace', 'name'],
    message: 'The attribute policy name must be unique in the workspace.',
    errorPath: 'name',
)]
class AttributePolicy extends AbstractUuidEntity implements AuditableInterface, AclObjectInterface, LoggableChangeSetInterface, \Stringable
{
    use CreatedAtTrait;
    use WorkspaceTrait;
    final public const int OBJECT_INDEX = 4;
    final public const string OBJECT_TYPE = 'attribute_policy';
    final public const string GROUP_READ = 'attrpol:r';
    final public const string GROUP_LIST = 'attrpol:i';

    /**
     * Override trait for annotation.
     */
    #[ORM\ManyToOne(targetEntity: Workspace::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['_'])]
    #[Assert\NotNull]
    protected ?Workspace $workspace = null;

    #[Groups([AttributePolicy::GROUP_LIST, AttributeDefinition::GROUP_LIST, AttributeDefinition::GROUP_READ])]
    #[ORM\Column(type: Types::STRING, length: 80)]
    #[Assert\NotNull]
    #[Assert\NotBlank]
    private ?string $name = null;

    #[Groups([AttributePolicy::GROUP_LIST])]
    #[ORM\Column(type: Types::BOOLEAN)]
    #[Assert\NotNull]
    private ?bool $editable = null;

    #[Groups([AttributePolicy::GROUP_LIST])]
    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    #[Assert\NotNull]
    private ?bool $public = null;

    /**
     * @var DoctrineCollection<int, AttributeDefinition>|null
     */
    #[ORM\OneToMany(mappedBy: 'policy', targetEntity: AttributeDefinition::class, cascade: ['remove'])]
    protected ?DoctrineCollection $definitions = null;

    /**
     * Unique key by workspace. Used to prevent duplicates.
     */
    #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
    private ?string $key = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups([AttributePolicy::GROUP_READ])]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $labels = null;

    public function __construct()
    {
        parent::__construct();
        $this->definitions = new ArrayCollection();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function __toString(): string
    {
        return sprintf('%s (%s)', $this->getName(), $this->getWorkspace()->getName());
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function setPublic(bool $public): void
    {
        $this->public = $public;
    }

    public function isEditable(): bool
    {
        return $this->editable;
    }

    public function setEditable(bool $editable): void
    {
        $this->editable = $editable;
    }

    public function getAclOwnerId(): string
    {
        return '';
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(?string $key): void
    {
        $this->key = $key;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLabels(): ?array
    {
        return $this->labels;
    }

    /**
     * @param array<string, mixed>|null $labels
     */
    public function setLabels(?array $labels): void
    {
        $this->labels = $labels;
    }
}
