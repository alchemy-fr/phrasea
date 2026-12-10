<?php

declare(strict_types=1);

namespace App\Attribute\Type;

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
class JsonAttributeType extends CodeAttributeType
{
    public const string NAME = 'json';

    /**
     * @return list<string>|null
     */
    #[\Override]
    public function validate(mixed $value): ?array
    {
        $errors = parent::validate($value);
        if (!empty($errors)) {
            return $errors;
        }

        try {
            json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['Invalid JSON: '.$e->getMessage()];
        }

        return null;
    }
}
