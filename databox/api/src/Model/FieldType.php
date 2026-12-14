<?php

declare(strict_types=1);

namespace App\Model;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Api\Provider\FieldTypeProvider;

#[ApiResource(
    shortName: 'field-type',
    operations: [
        new Get(),
        new GetCollection(),
    ],
    normalizationContext: ['enable_max_depth' => true],
    provider: FieldTypeProvider::class,
)]
class FieldType
{
    #[ApiProperty(identifier: true)]
    private string $name;

    private string $displayName;

    /**
     * The types an attribute definition of this type can be changed to, its existing values being converted.
     *
     * @var string[]
     */
    private array $changeableTo = [];

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): void
    {
        $this->displayName = $displayName;
    }

    /**
     * @return string[]
     */
    public function getChangeableTo(): array
    {
        return $this->changeableTo;
    }

    /**
     * @param string[] $changeableTo
     */
    public function setChangeableTo(array $changeableTo): void
    {
        $this->changeableTo = $changeableTo;
    }
}
