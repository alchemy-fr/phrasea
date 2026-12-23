<?php

declare(strict_types=1);

namespace Alchemy\TestBundle\Helper;

/**
 * Finds the `<word>` written outside code in the descriptions of an OpenAPI document.
 *
 * The documentation builder compiles the descriptions as MDX, where a `<word>` outside code is a JSX tag:
 * the build of the documentation fails, or the word is missing from the page.
 */
final class OpenApiMarkupFinder
{
    private const array TEXT_KEYS = ['description', 'summary'];

    /**
     * Values of the API, not rendered as Markdown.
     */
    private const array VALUE_KEYS = ['example', 'examples', 'default', 'enum', 'const'];

    /**
     * Fenced code blocks and inline code, split the way docusaurus-plugin-openapi-docs does before escaping
     * a description: it leaves them as they are.
     */
    private const string CODE = '/(^```.*[\s\S]*?```$|`[^`].+?`)/m';

    private const string MARKUP = '/<\/?[A-Za-z](?:[^<>\n]{0,40}>|[\w.-]*)/';

    /**
     * @param array<array-key, mixed> $document the decoded OpenAPI document
     *
     * @return list<string> one "JSON pointer: markup found" per description or summary
     */
    public static function find(array $document): array
    {
        $found = [];
        self::walk($document, '', false, $found);

        return $found;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param bool                    $names whether the keys of the node are names chosen by the API (properties of a schema)
     * @param list<string>            $found
     */
    private static function walk(array $node, string $pointer, bool $names, array &$found): void
    {
        foreach ($node as $key => $value) {
            $path = $pointer.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key);

            if (is_array($value)) {
                if ($names || !in_array($key, self::VALUE_KEYS, true)) {
                    self::walk($value, $path, !$names && 'properties' === $key, $found);
                }
            } elseif (is_string($value) && !$names && in_array($key, self::TEXT_KEYS, true)) {
                $text = preg_replace(self::CODE, '', $value);
                if (preg_match_all(self::MARKUP, $text, $matches) > 0) {
                    $found[] = $path.': '.implode(', ', array_unique($matches[0]));
                }
            }
        }
    }
}
