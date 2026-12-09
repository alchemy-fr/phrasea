<?php

declare(strict_types=1);

namespace App\Attribute\Type;

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
class HtmlAttributeType extends CodeAttributeType
{
    public const string NAME = 'html';

    public function __construct(private readonly \HTMLPurifier $HTMLPurifier)
    {
    }

    #[\Override]
    public function normalizeValue(mixed $value): mixed
    {
        if (is_string($value) && !empty(trim($value))) {
            $value = $this->HTMLPurifier->purify($value);
        }

        return parent::normalizeValue($value);
    }

    #[\Override]
    public function denormalizeValue(?string $value): mixed
    {
        return $this->purify($value);
    }

    #[\Override]
    public function normalizeElasticsearchValue(?string $value): mixed
    {
        if (null === $value) {
            return null;
        }

        return strip_tags($value);
    }

    private function purify(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        return $this->HTMLPurifier->purify($value);
    }

    #[\Override]
    public function supportsAggregation(): bool
    {
        return false;
    }
}
