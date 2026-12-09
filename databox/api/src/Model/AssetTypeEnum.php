<?php

declare(strict_types=1);

namespace App\Model;

enum AssetTypeEnum: int
{
    case Asset = 1;
    case Story = 2;
    case Both = 3;

    /**
     * @return list<int>
     */
    public static function values(): array
    {
        return [
            self::Asset->value,
            self::Story->value,
            self::Both->value,
        ];
    }

    /**
     * @return array<string, self>
     */
    public static function getChoices(): array
    {
        $choices = [];
        foreach (self::cases() as $case) {
            $choices[$case->name] = $case;
        }

        return $choices;
    }
}
