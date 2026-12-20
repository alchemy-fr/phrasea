<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use App\Entity\Traits\OwnerIdTrait;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The last audit of an entity list by a user (see AuditEntityListTask): computed with the rights of
 * that user, it is only shown to them, and their next audit of the list replaces it.
 */
#[ORM\Table]
#[ORM\UniqueConstraint(name: 'uniq_entity_list_audit_owner', columns: ['list_id', 'owner_id'])]
#[ORM\Entity]
class EntityListAudit extends AbstractUuidEntity
{
    use OwnerIdTrait;

    #[ORM\ManyToOne(targetEntity: EntityList::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?EntityList $list = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $generatedAt = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $report = [];

    public function getList(): ?EntityList
    {
        return $this->list;
    }

    public function setList(?EntityList $list): void
    {
        $this->list = $list;
    }

    public function getGeneratedAt(): ?\DateTimeImmutable
    {
        return $this->generatedAt;
    }

    public function setGeneratedAt(?\DateTimeImmutable $generatedAt): void
    {
        $this->generatedAt = $generatedAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function getReport(): array
    {
        return $this->report;
    }

    /**
     * @param array<string, mixed> $report
     */
    public function setReport(array $report): void
    {
        $this->report = $report;
    }
}
