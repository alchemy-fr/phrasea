<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Attribute;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p1')]
final readonly class AttributeDefinitionReindexAssets
{
    public function __construct(
        public string $id,
    ) {
    }
}
