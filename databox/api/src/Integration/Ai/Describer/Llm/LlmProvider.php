<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Llm;

/**
 * The LLM providers: Anthropic through its Messages API, the others through the OpenAI-compatible
 * Chat Completions API.
 */
final class LlmProvider
{
    public const string OPENAI = 'openai';
    public const string ANTHROPIC = 'anthropic';
    public const string OLLAMA = 'ollama';
    public const string MISTRAL = 'mistral';
    public const string GEMINI = 'gemini';
    public const string OPENROUTER = 'openrouter';
    /** Any other server of the Chat Completions API (vLLM, LM Studio…), at the given base URL */
    public const string OPENAI_COMPATIBLE = 'openai_compatible';

    public const array ALL = [
        self::OPENAI,
        self::ANTHROPIC,
        self::OLLAMA,
        self::MISTRAL,
        self::GEMINI,
        self::OPENROUTER,
        self::OPENAI_COMPATIBLE,
    ];

    private const array DEFAULT_BASE_URLS = [
        self::OPENAI => 'https://api.openai.com/v1',
        self::OLLAMA => 'http://ollama:11434/v1',
        self::MISTRAL => 'https://api.mistral.ai/v1',
        self::GEMINI => 'https://generativelanguage.googleapis.com/v1beta/openai',
        self::OPENROUTER => 'https://openrouter.ai/api/v1',
    ];

    /**
     * The providers usually self-hosted, reached without a key.
     */
    private const array WITHOUT_API_KEY = [
        self::OLLAMA,
        self::OPENAI_COMPATIBLE,
    ];

    public static function requiresApiKey(string $provider): bool
    {
        return !in_array($provider, self::WITHOUT_API_KEY, true);
    }

    public static function acceptsBaseUrl(string $provider): bool
    {
        return self::ANTHROPIC !== $provider;
    }

    public static function requiresBaseUrl(string $provider): bool
    {
        return self::OPENAI_COMPATIBLE === $provider;
    }

    /**
     * The base URL of the Chat Completions API (without "/chat/completions").
     */
    public static function getBaseUrl(string $provider, ?string $baseUrl): ?string
    {
        if (!self::acceptsBaseUrl($provider)) {
            return null;
        }

        $baseUrl = null !== $baseUrl ? trim($baseUrl) : '';

        return '' !== $baseUrl ? rtrim($baseUrl, '/') : (self::DEFAULT_BASE_URLS[$provider] ?? null);
    }
}
