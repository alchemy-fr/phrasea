<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use App\Util\Checksum;

/**
 * Reads the sidecar files of a delivered file "<file>":
 *
 * - "<file>.sha256", "<file>.md5": its checksum, as written by sha256sum / md5sum
 *   ("<hex>  <name>"), or the bare digest;
 * - "<file>.json": a JSON object of fields (nested objects are read by dotted paths);
 * - "<file>.xml": the child elements of the root element, as fields (the text of an element,
 *   a list for a repeated element, an object for an element with children).
 */
final class SidecarReader
{
    public const array CHECKSUM_EXTENSIONS = [
        'sha256' => Checksum::SHA256,
        'md5' => Checksum::MD5,
    ];

    public const array METADATA_EXTENSIONS = ['json', 'xml'];

    /**
     * @return list<string> the extensions of the sidecar files, by increasing priority
     */
    public static function getExtensions(): array
    {
        return [...array_keys(self::CHECKSUM_EXTENSIONS), ...self::METADATA_EXTENSIONS];
    }

    /**
     * @return array<string, mixed> the fields given by the sidecar
     *
     * @throws \InvalidArgumentException when the sidecar cannot be read
     */
    public static function read(string $extension, string $content): array
    {
        if (isset(self::CHECKSUM_EXTENSIONS[$extension])) {
            return ['checksum' => self::readChecksum($content, self::CHECKSUM_EXTENSIONS[$extension])];
        }

        return match ($extension) {
            'json' => self::readJson($content),
            'xml' => self::readXml($content),
            default => throw new \InvalidArgumentException(sprintf('Unsupported sidecar ".%s"', $extension)),
        };
    }

    private static function readChecksum(string $content, string $algorithm): string
    {
        $digest = (string) strtok(trim($content), " \t\r\n*");
        try {
            return Checksum::normalize($digest, $algorithm);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(sprintf('Invalid .%s sidecar: %s', array_search($algorithm, self::CHECKSUM_EXTENSIONS, true), $e->getMessage()), 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJson(string $content): array
    {
        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(sprintf('Invalid JSON sidecar: %s', $e->getMessage()), 0, $e);
        }
        if (!is_array($data) || ([] !== $data && array_is_list($data))) {
            throw new \InvalidArgumentException('Invalid JSON sidecar: a JSON object is expected');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private static function readXml(string $content): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            // No network access, no entity substitution: the content comes from a supplier
            $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET);
            if (false === $xml) {
                $error = libxml_get_last_error();

                throw new \InvalidArgumentException(sprintf('Invalid XML sidecar: %s', false !== $error ? trim($error->message) : 'unreadable'));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $fields = self::readXmlChildren($xml);

        return is_array($fields) ? $fields : [];
    }

    /**
     * @return array<string, mixed>|string
     */
    private static function readXmlChildren(\SimpleXMLElement $element): array|string
    {
        if (0 === $element->count()) {
            return trim((string) $element);
        }

        $fields = [];
        $repeated = [];
        foreach ($element->children() as $name => $child) {
            $value = self::readXmlChildren($child);
            if (!array_key_exists($name, $fields)) {
                $fields[$name] = $value;

                continue;
            }
            if (!isset($repeated[$name])) {
                $fields[$name] = [$fields[$name]];
                $repeated[$name] = true;
            }
            $fields[$name][] = $value;
        }

        return $fields;
    }
}
