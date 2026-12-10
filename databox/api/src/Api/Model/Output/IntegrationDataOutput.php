<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use Symfony\Component\Serializer\Attribute\Groups;

class IntegrationDataOutput extends AbstractUuidOutput
{
    #[Groups([WorkspaceIntegration::GROUP_LIST, IntegrationData::GROUP_LIST])]
    private string $name;

    #[Groups([WorkspaceIntegration::GROUP_LIST, IntegrationData::GROUP_LIST])]
    private ?string $keyId = null;

    #[Groups([WorkspaceIntegration::GROUP_LIST, IntegrationData::GROUP_LIST])]
    private mixed $value = null;

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function setValue(mixed $value): void
    {
        $this->value = $value;
    }

    public function getKeyId(): ?string
    {
        return $this->keyId;
    }

    public function setKeyId(?string $keyId): void
    {
        $this->keyId = $keyId;
    }
}
