<?php

declare(strict_types=1);

namespace App\Integration\Ai\Llm;

/**
 * A request for a structured answer, independent of the provider.
 */
final readonly class LlmRequest
{
    public const string DEFAULT_SCHEMA_NAME = 'structured_output';

    /**
     * @param array<string, mixed> $schema     JSON Schema of the expected object
     * @param list<LlmImage>       $images     sent in this order, before the user text
     * @param string               $schemaName name of the schema, for the providers asking for one
     */
    public function __construct(
        public string $systemPrompt,
        public string $userText,
        public array $schema,
        public int $maxTokens,
        public array $images = [],
        public string $schemaName = self::DEFAULT_SCHEMA_NAME,
    ) {
    }

    public function hasImages(): bool
    {
        return [] !== $this->images;
    }
}
