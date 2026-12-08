<?php

declare(strict_types=1);

namespace App\Integration\Ai\Llm;

use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationConfig;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * The provider, model and credentials of the integrations calling an LLM.
 */
trait LlmConfigTrait
{
    final public const int DEFAULT_TIMEOUT = 120;

    protected function appendLlmNodes(NodeBuilder $builder, int $defaultMaxTokens): void
    {
        $builder
            ->enumNode('provider')
                ->values(LlmProvider::ALL)
                ->isRequired()
                ->info('API of the model: "openai_compatible" for any other server of the OpenAI Chat Completions API (vLLM, LM Studio…)')
            ->end()
            ->scalarNode('baseUrl')
                ->defaultNull()
                ->info('Base URL of the Chat Completions API, overriding the default one of the provider (required for "openai_compatible", not for "anthropic"). A server of the private network must be listed in INTEGRATION_PRIVATE_ORIGINS.')
                ->example('http://ollama:11434/v1')
                ->attribute(ConfigWidget::ATTR_URL, true)
            ->end()
            ->scalarNode('apiKey')
                ->defaultNull()
                ->info('API key of the provider (not required for "ollama" and "openai_compatible")')
                ->attribute(ConfigWidget::ATTR_SECRET, true)
            ->end()
            ->scalarNode('model')
                ->isRequired()
                ->cannotBeEmpty()
                ->info('A multimodal model of the provider')
                ->example(['claude-opus-5-5', 'gpt-5', 'llama3.2-vision', 'mistral-medium-latest'])
            ->end()
            ->integerNode('maxTokens')
                ->defaultValue($defaultMaxTokens)
                ->min(256)
                ->info('Tokens the model may answer at most')
            ->end()
            ->integerNode('timeout')
                ->defaultValue(self::DEFAULT_TIMEOUT)
                ->min(10)
                ->info('Seconds the provider may take to answer')
            ->end()
        ;
    }

    protected function validateLlmConfiguration(IntegrationConfig $config): void
    {
        $provider = (string) $config['provider'];
        $baseUrl = $config->getClientValue('baseUrl');
        $hasBaseUrl = is_string($baseUrl) && '' !== trim($baseUrl);
        if ($hasBaseUrl && !LlmProvider::acceptsBaseUrl($provider)) {
            throw self::createConfigException('baseUrl', sprintf('The provider "%s" takes no base URL', $provider));
        }
        if (!$hasBaseUrl && LlmProvider::requiresBaseUrl($provider)) {
            throw self::createConfigException('baseUrl', sprintf('The provider "%s" requires a base URL', $provider));
        }
        if ($hasBaseUrl && !self::isHttpUrl(trim($baseUrl))) {
            throw self::createConfigException('baseUrl', 'The base URL must be an http(s) URL');
        }

        $apiKey = $config->getClientValue('apiKey');
        if (LlmProvider::requiresApiKey($provider) && (!is_string($apiKey) || '' === trim($apiKey))) {
            throw self::createConfigException('apiKey', sprintf('The provider "%s" requires an API key', $provider));
        }
    }

    private static function isHttpUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return false !== filter_var($url, FILTER_VALIDATE_URL)
            && in_array(is_string($scheme) ? strtolower($scheme) : null, ['http', 'https'], true);
    }

    private static function createConfigException(string $path, string $message, ?\Throwable $previous = null): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException($message, 0, $previous);
        $e->setPath('root.'.$path);

        return $e;
    }
}
