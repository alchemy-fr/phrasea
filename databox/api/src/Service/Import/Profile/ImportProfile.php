<?php

declare(strict_types=1);

namespace App\Service\Import\Profile;

use App\Integration\Core\RemoteInbox\RemoteInboxIntegration;
use App\Integration\IntegrationConfig;
use App\Util\Checksum;

/**
 * The import profile of an integration (see ImportProfileConfiguration): read once per import.
 *
 * @phpstan-type MappingRule array{field: string, target: string, split: string|null, locale: string|null}
 * @phpstan-type DefaultAttribute array{attribute: string, value: scalar, locale: string|null}
 */
final readonly class ImportProfile
{
    /**
     * @param list<MappingRule>      $mapping
     * @param list<DefaultAttribute> $defaultAttributes
     * @param list<string>           $notifyEmails
     * @param string|null            $collectionPath    the "{field}" template of the collection path of each entry
     *                                                  (remote inbox), empty for the collection of the import
     */
    public function __construct(
        public ?string $keyTemplate = null,
        public array $mapping = [],
        public array $defaultAttributes = [],
        public string $checksumAlgorithm = Checksum::SHA256,
        public bool $checksumRequired = false,
        public array $notifyEmails = [],
        public ?string $collectionPath = null,
    ) {
    }

    public static function fromConfig(IntegrationConfig $config): self
    {
        $mapping = [];
        foreach ($config['mapping'] ?? [] as $rule) {
            $mapping[] = [
                'field' => (string) $rule['field'],
                'target' => (string) $rule['target'],
                'split' => self::nonEmpty($rule['split'] ?? null, false),
                'locale' => self::nonEmpty($rule['locale'] ?? null),
            ];
        }

        $defaultAttributes = [];
        foreach ($config['defaults']['attributes'] ?? [] as $default) {
            $value = $default['value'] ?? null;
            if (!is_scalar($value) || '' === $value) {
                continue;
            }
            $defaultAttributes[] = [
                'attribute' => (string) $default['attribute'],
                'value' => $value,
                'locale' => self::nonEmpty($default['locale'] ?? null),
            ];
        }

        $collectionPath = null;
        if (RemoteInboxIntegration::NAME === $config->getIntegration()::getName()) {
            $collectionPath = trim((string) ($config['collectionPath'] ?? ''));
        }

        return new self(
            keyTemplate: self::nonEmpty($config['keyTemplate'] ?? null),
            mapping: $mapping,
            defaultAttributes: $defaultAttributes,
            checksumAlgorithm: (string) ($config['checksum']['algorithm'] ?? Checksum::SHA256),
            checksumRequired: (bool) ($config['checksum']['required'] ?? false),
            notifyEmails: array_values(array_filter(
                array_map(static fn (mixed $email): string => trim((string) $email), $config['notify']['emails'] ?? []),
                static fn (string $email): bool => '' !== $email,
            )),
            collectionPath: $collectionPath,
        );
    }

    /**
     * Whether a mapping rule sets this target.
     */
    public function maps(string $target): bool
    {
        foreach ($this->mapping as $rule) {
            if ($rule['target'] === $target) {
                return true;
            }
        }

        return false;
    }

    private static function nonEmpty(mixed $value, bool $trim = true): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = (string) $value;
        if ($trim) {
            $value = trim($value);
        }

        return '' !== $value ? $value : null;
    }
}
