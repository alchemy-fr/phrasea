<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

final readonly class TikaResult
{
    public function __construct(
        public string $text,
        /** The text was cut at the write limit (TikaOptions::$maxLength) */
        public bool $truncated = false,
    ) {
    }
}
