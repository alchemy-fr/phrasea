<?php

declare(strict_types=1);

namespace App\Util;

/**
 * A checksum given with a file, checked against its raw bytes: "<algorithm>:<hex>"
 * (e.g. "sha256:9f86…"), or a bare hexadecimal digest of a default algorithm.
 */
final class Checksum
{
    public const string SHA256 = 'sha256';
    public const string SHA1 = 'sha1';
    public const string MD5 = 'md5';

    /**
     * Length of the hexadecimal digest, by algorithm.
     */
    public const array ALGORITHMS = [
        self::SHA256 => 64,
        self::SHA1 => 40,
        self::MD5 => 32,
    ];

    /**
     * @return string "<algorithm>:<lowercase hex>"
     *
     * @throws \InvalidArgumentException
     */
    public static function normalize(string $value, string $defaultAlgorithm = self::SHA256): string
    {
        [$algorithm, $hex] = self::parse($value, $defaultAlgorithm);

        return $algorithm.':'.$hex;
    }

    /**
     * @return array{string, string} the algorithm and the lowercase hexadecimal digest
     *
     * @throws \InvalidArgumentException
     */
    public static function parse(string $value, string $defaultAlgorithm = self::SHA256): array
    {
        $value = trim($value);
        $algorithm = $defaultAlgorithm;
        if (false !== $pos = strpos($value, ':')) {
            $algorithm = strtolower(trim(substr($value, 0, $pos)));
            $value = trim(substr($value, $pos + 1));
        }

        if (!isset(self::ALGORITHMS[$algorithm])) {
            throw new \InvalidArgumentException(sprintf('Unsupported checksum algorithm "%s" (expected one of: %s)', $algorithm, implode(', ', array_keys(self::ALGORITHMS))));
        }

        $hex = strtolower($value);
        if (!preg_match('/^[0-9a-f]+$/', $hex) || strlen($hex) !== self::ALGORITHMS[$algorithm]) {
            throw new \InvalidArgumentException(sprintf('Invalid %s checksum: %d hexadecimal characters expected', $algorithm, self::ALGORITHMS[$algorithm]));
        }

        return [$algorithm, $hex];
    }

    /**
     * @param string $expected a normalized checksum (see normalize())
     *
     * @return string|null the error when the file does not match
     */
    public static function checkFile(string $path, string $expected): ?string
    {
        [$algorithm, $hex] = self::parse($expected);
        $actual = hash_file($algorithm, $path);
        if (false === $actual) {
            throw new \RuntimeException(sprintf('Cannot read the file "%s"', $path));
        }

        return self::describeMismatch($algorithm, $hex, $actual);
    }

    /**
     * @return string|null the error when the digests differ
     */
    public static function describeMismatch(string $algorithm, string $expectedHex, string $actualHex): ?string
    {
        if (hash_equals($expectedHex, $actualHex)) {
            return null;
        }

        return sprintf('Checksum mismatch: expected %s:%s, got %s:%s', $algorithm, $expectedHex, $algorithm, $actualHex);
    }
}
