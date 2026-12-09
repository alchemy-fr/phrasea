<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\SavedSearch\RecentSearch;
use Symfony\Component\Serializer\Attribute\Groups;

class RecentSearchOutput extends AbstractUuidOutput
{
    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(jsonSchemaContext: [
        'type' => 'object',
        'properties' => [
            'query' => ['type' => 'string'],
            'conditions' => ['type' => 'array'],
            'sortBy' => ['type' => 'array'],
        ],
    ])]
    #[Groups([RecentSearch::GROUP_READ])]
    public array $data = [];

    #[Groups([RecentSearch::GROUP_READ])]
    public ?\DateTimeImmutable $usedAt = null;
}
