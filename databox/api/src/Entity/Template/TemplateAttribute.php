<?php

declare(strict_types=1);

namespace App\Entity\Template;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use App\Api\Model\Input\Template\TemplateAttributeInput;
use App\Api\Model\Output\AttributeOutput;
use App\Api\Processor\InputMapperProcessor;
use App\Entity\Core\AbstractBaseAttribute;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'template-attribute',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(security: 'is_granted("EDIT", object)', processor: InputMapperProcessor::class),
    ],
    normalizationContext: [
        'groups' => [Attribute::GROUP_LIST],
    ],
    input: TemplateAttributeInput::class,
    output: AttributeOutput::class,
)]
#[ORM\Entity]
class TemplateAttribute extends AbstractBaseAttribute
{
    #[ORM\ManyToOne(targetEntity: AssetDataTemplate::class, inversedBy: 'attributes')]
    #[ORM\JoinColumn(nullable: false)]
    private ?AssetDataTemplate $template = null;

    #[ORM\ManyToOne(targetEntity: AttributeDefinition::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups([AssetDataTemplate::GROUP_READ])]
    protected ?AttributeDefinition $definition = null;

    /**
     * Unique ID to group translations of the same attribute.
     */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?string $translationId = null;

    /**
     * Unique ID to group translations of the same attribute.
     */
    #[ORM\ManyToOne(targetEntity: TemplateAttribute::class, inversedBy: 'translations')]
    #[ORM\JoinColumn(nullable: true)]
    private ?self $translationOrigin = null;

    /**
     * Hashed value of the original translated string.
     */
    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $translationOriginHash = null;

    /**
     * @var DoctrineCollection<int, TemplateAttribute>
     */
    #[ORM\OneToMany(targetEntity: TemplateAttribute::class, mappedBy: 'translationOrigin', cascade: ['remove'])]
    #[ORM\JoinColumn(nullable: true)]
    private DoctrineCollection $translations;

    public function __construct(UuidInterface|string|null $id = null)
    {
        parent::__construct($id);
        $this->translations = new ArrayCollection();
    }

    public function getDefinition(): ?AttributeDefinition
    {
        return $this->definition;
    }

    public function setDefinition(?AttributeDefinition $definition): void
    {
        $this->definition = $definition;
    }

    public function getTranslationId(): ?string
    {
        return $this->translationId;
    }

    public function setTranslationId(?string $translationId): void
    {
        $this->translationId = $translationId;
    }

    public function getTranslationOrigin(): ?TemplateAttribute
    {
        return $this->translationOrigin;
    }

    public function setTranslationOrigin(?TemplateAttribute $translationOrigin): void
    {
        $this->translationOrigin = $translationOrigin;
    }

    /**
     * @return DoctrineCollection<int, TemplateAttribute>
     */
    public function getTranslations(): DoctrineCollection
    {
        return $this->translations;
    }

    public function getTranslationOriginHash(): ?string
    {
        return $this->translationOriginHash;
    }

    public function setTranslationOriginHash(?string $translationOriginHash): void
    {
        $this->translationOriginHash = $translationOriginHash;
    }

    public function getTemplate(): ?AssetDataTemplate
    {
        return $this->template;
    }

    public function setTemplate(?AssetDataTemplate $template): void
    {
        $this->template = $template;
    }
}
