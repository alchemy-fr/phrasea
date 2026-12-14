<?php

declare(strict_types=1);

namespace App\Service\Import\Profile;

use App\Entity\Core\Collection;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationConfig;
use App\Util\Checksum;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * The configuration nodes of an import profile, shared by the integrations creating asset
 * imports (core.asset_import, core.remote_inbox): where the assets go, how the fields of a
 * supplier map to an entry, the default values, the checksum policy and who is told of the
 * failures. See ImportProfile and ImportEntryMapper.
 */
final class ImportProfileConfiguration
{
    /**
     * Targets of a mapping, besides "attributes.<slug>".
     */
    public const array TARGETS = [
        'name',
        'key',
        'externalId',
        'path',
        'collection',
        'privacy',
        'sourceUrl',
        'sourceName',
        'sourceType',
        'checksum',
    ];

    public const string ATTRIBUTE_TARGET_PREFIX = 'attributes.';

    public static function build(NodeBuilder $builder, ?string $defaultKeyTemplate = null): void
    {
        $builder
            ->scalarNode('collectionId')
                ->info('The collection receiving the imported assets (the workspace root otherwise)')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Collection->value)
            ->end()
            ->integerNode('privacy')
                ->min(WorkspaceItemPrivacyInterface::SECRET)
                ->max(WorkspaceItemPrivacyInterface::PUBLIC)
                ->info('The privacy of the imported assets which do not set one (0: secret … 5: public)')
                ->example((string) WorkspaceItemPrivacyInterface::PRIVATE_IN_WORKSPACE)
            ->end()
        ;

        $keyTemplate = $builder
            ->scalarNode('keyTemplate')
                ->info('The unique key of the asset, made of "{field}" placeholders of the entry: an entry whose key already exists is skipped. Empty: the "key" of the entry')
                ->example('{supplier}-{sku}');
        if (null !== $defaultKeyTemplate) {
            $keyTemplate->defaultValue($defaultKeyTemplate);
        }

        $builder
            ->arrayNode('mapping')
                ->info('Turns the fields of the supplier into the fields of an entry; the fields not mapped are read as they are')
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('field')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->info('The field of the supplier, a dotted path for nested JSON (e.g. "meta.headline")')
                            ->example('headline')
                        ->end()
                        ->scalarNode('target')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->info(sprintf('The field of the entry: %s, or "attributes.<slug>"', implode(', ', self::TARGETS)))
                            ->example('attributes.title')
                        ->end()
                        ->scalarNode('split')
                            ->defaultNull()
                            ->info('Splits a text into a list of values with this separator (e.g. "," for keywords)')
                            ->example(',')
                        ->end()
                        ->scalarNode('locale')
                            ->defaultNull()
                            ->info('The locale of the attribute value (attributes only)')
                            ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Language->value)
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('defaults')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('attributes')
                        ->info('Attribute values set when the entry gives none for this attribute (and locale); several values of a multiple attribute make a list')
                        ->arrayPrototype()
                            ->children()
                                ->scalarNode('attribute')
                                    ->isRequired()
                                    ->cannotBeEmpty()
                                    ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                                ->end()
                                ->scalarNode('value')
                                    ->isRequired()
                                ->end()
                                ->scalarNode('locale')
                                    ->defaultNull()
                                    ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Language->value)
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('checksum')
                ->addDefaultsIfNotSet()
                ->info('The "checksum" of an entry ("sha256:<hex>", "md5:<hex>" or a bare hex digest) is checked against the received bytes: a file that does not match is refused')
                ->children()
                    ->enumNode('algorithm')
                        ->values(array_keys(Checksum::ALGORITHMS))
                        ->defaultValue(Checksum::SHA256)
                        ->info('The algorithm of a bare hex digest')
                    ->end()
                    ->booleanNode('required')
                        ->defaultFalse()
                        ->info('An entry with a file but without checksum is refused')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('notify')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('emails')
                        ->info('Also told when an import fails or has failed entries (the owner of the integration always is)')
                        ->scalarPrototype()
                            ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Email->value)
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    /**
     * @throws InvalidConfigurationException
     */
    public static function validate(IntegrationConfig $config, EntityManagerInterface $em): void
    {
        $collectionId = $config['collectionId'] ?? null;
        if (null !== $collectionId && '' !== $collectionId) {
            $collection = Uuid::isValid((string) $collectionId) ? $em->find(Collection::class, $collectionId) : null;
            if (!$collection instanceof Collection || $collection->getWorkspaceId() !== $config->getWorkspaceId()) {
                throw self::createException('collectionId', sprintf('Collection "%s" not found in the workspace', $collectionId));
            }
        }

        foreach ($config['mapping'] ?? [] as $i => $rule) {
            if (!self::isValidTarget($rule['target'] ?? null)) {
                throw self::createException('mapping.'.$i.'.target', sprintf('Invalid target "%s": one of %s, or "attributes.<slug>"', is_scalar($rule['target'] ?? null) ? $rule['target'] : '', implode(', ', self::TARGETS)));
            }
        }

        foreach ($config['notify']['emails'] ?? [] as $i => $email) {
            if (!is_string($email) || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw self::createException('notify.emails.'.$i, sprintf('"%s" is not a valid email address', is_scalar($email) ? $email : get_debug_type($email)));
            }
        }
    }

    public static function isValidTarget(mixed $target): bool
    {
        if (!is_string($target)) {
            return false;
        }

        if (str_starts_with($target, self::ATTRIBUTE_TARGET_PREFIX)) {
            return '' !== trim(substr($target, strlen(self::ATTRIBUTE_TARGET_PREFIX)));
        }

        return in_array($target, self::TARGETS, true);
    }

    private static function createException(string $path, string $message): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException($message);
        $e->setPath('root.'.$path);

        return $e;
    }
}
