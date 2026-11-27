<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\DateTimeAttributeType;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\HtmlAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Entity\Core\AttributeDefinition;
use Psr\Log\LoggerInterface;

/**
 * The values the model is asked for, as a JSON Schema (structured output) and as a list in the
 * user message (some models barely read the descriptions of the schema).
 */
final readonly class DescriptionSchemaBuilder
{
    /**
     * Attribute types the model can fill. Keep in sync with the client (AttributeDefinitionsTab).
     */
    final public const array SUPPORTED_TYPES = [
        TextAttributeType::NAME,
        TextareaAttributeType::NAME,
        HtmlAttributeType::NAME,
        KeywordAttributeType::NAME,
        NumberAttributeType::NAME,
        BooleanAttributeType::NAME,
        DateAttributeType::NAME,
        DateTimeAttributeType::NAME,
        EntityAttributeType::NAME,
    ];

    private const string LOCALE_SEPARATOR = '__';

    public function __construct(
        private EntityVocabularyProvider $vocabularyProvider,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param AttributeDefinition[] $definitions    the definitions of the workspace
     * @param string[]              $restrictSlugs  only these attributes, all of them when empty
     * @param string[]              $locales        enabled locales of the workspace
     * @param string                $language       language of the attributes that are not translatable
     * @param bool                  $createEntities whether new terms may be added to the entity lists allowing it
     *
     * @return DescriptionTarget[]
     */
    public function getTargets(array $definitions, array $restrictSlugs, array $locales, string $language, bool $createEntities): array
    {
        $targets = [];
        foreach ($definitions as $definition) {
            $slug = (string) $definition->getSlug();
            $prompt = $definition->getAiPrompt();
            if (null === $prompt || !$definition->isEnabled() || !$definition->isEditable()) {
                continue;
            }
            if ([] !== $restrictSlugs && !in_array($slug, $restrictSlugs, true)) {
                continue;
            }
            if (!in_array($definition->getType(), self::SUPPORTED_TYPES, true)) {
                $this->logger->debug(sprintf('AI describer: attribute "%s" of type "%s" cannot be described', $slug, $definition->getType()));
                continue;
            }

            if (EntityAttributeType::NAME === $definition->getType()) {
                if (null !== $target = $this->getEntityTarget($definition, $language, $createEntities)) {
                    $targets[] = $target;
                }
                continue;
            }

            if ($definition->isTranslatable()) {
                foreach ($locales ?: [$language] as $locale) {
                    $locale = LocaleUtil::normalizeLocale($locale);
                    $targets[] = new DescriptionTarget($definition, $slug.self::LOCALE_SEPARATOR.$locale, $locale, $locale);
                }
            } else {
                $targets[] = new DescriptionTarget($definition, $slug, $language);
            }
        }

        return $targets;
    }

    private function getEntityTarget(AttributeDefinition $definition, string $language, bool $createEntities): ?DescriptionTarget
    {
        $list = $definition->getEntityList();
        if (null === $list) {
            return null;
        }

        $vocabulary = $this->vocabularyProvider->load($list, $language, $createEntities);
        if ($vocabulary->isOverflowing()) {
            $this->logger->warning(sprintf('AI describer: the entity list "%s" of attribute "%s" has more than %d terms, the attribute is not described', $list->getName(), $definition->getSlug(), EntityVocabulary::MAX_TERMS));

            return null;
        }
        if ([] === $vocabulary->getTerms() && !$vocabulary->isAllowNew()) {
            $this->logger->debug(sprintf('AI describer: the entity list "%s" of attribute "%s" has no term to choose', $list->getName(), $definition->getSlug()));

            return null;
        }

        return new DescriptionTarget($definition, (string) $definition->getSlug(), $language, null, $vocabulary);
    }

    /**
     * Every property is required and nullable: null stands for "not enough information".
     *
     * @param DescriptionTarget[] $targets
     *
     * @return array<string, mixed>
     */
    public function buildSchema(array $targets): array
    {
        $properties = [];
        foreach ($targets as $target) {
            $value = self::getValueSchema($target);
            if ($target->isMultiple()) {
                $value = [
                    'type' => 'array',
                    'items' => $value,
                ];
            }

            $properties[$target->key] = [
                'description' => self::describe($target),
                'anyOf' => [
                    $value,
                    ['type' => 'null'],
                ],
            ];
        }

        return [
            'type' => 'object',
            'properties' => $properties ?: new \stdClass(),
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /**
     * @param DescriptionTarget[] $targets
     */
    public function buildFieldList(array $targets): string
    {
        $lines = [];
        foreach ($targets as $target) {
            $line = sprintf('- "%s": %s', $target->key, self::describe($target));
            if (null !== $vocabulary = $target->vocabulary) {
                $terms = self::quoteTerms($vocabulary->getTerms());
                if ($vocabulary->isAllowNew()) {
                    $line .= '' !== $terms ? sprintf(' Prefer one of the existing terms: %s; give a new term only when none fits.', $terms) : ' Give short terms.';
                } else {
                    $line .= sprintf(' Allowed values only: %s.', $terms);
                }
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getValueSchema(DescriptionTarget $target): array
    {
        $vocabulary = $target->vocabulary;
        if (null !== $vocabulary && !$vocabulary->isAllowNew()) {
            return [
                'type' => 'string',
                'enum' => $vocabulary->getTerms(),
            ];
        }

        return match ($target->getType()) {
            NumberAttributeType::NAME => ['type' => 'number'],
            BooleanAttributeType::NAME => ['type' => 'boolean'],
            default => ['type' => 'string'],
        };
    }

    private static function describe(DescriptionTarget $target): string
    {
        $definition = $target->definition;
        $format = match ($target->getType()) {
            NumberAttributeType::NAME => 'a number',
            BooleanAttributeType::NAME => 'true or false',
            DateAttributeType::NAME => 'a date formatted YYYY-MM-DD',
            DateTimeAttributeType::NAME => 'a date and time in ISO 8601 (YYYY-MM-DDTHH:MM:SS with a time zone)',
            HtmlAttributeType::NAME => 'HTML text',
            EntityAttributeType::NAME => 'a term',
            default => 'text',
        };
        if ($target->isMultiple()) {
            $format = sprintf('a list of values, each one %s', $format);
        }

        $language = in_array($target->getType(), [NumberAttributeType::NAME, BooleanAttributeType::NAME, DateAttributeType::NAME, DateTimeAttributeType::NAME], true)
            ? ''
            : sprintf(', written in %s', self::getLanguageName($target->language));

        return sprintf('%s (%s%s). %s', $definition->getName(), $format, $language, trim((string) $definition->getAiPrompt()));
    }

    private static function getLanguageName(string $locale): string
    {
        $name = \Locale::getDisplayName($locale, 'en');

        return is_string($name) && '' !== $name && $name !== $locale ? sprintf('%s (%s)', $name, $locale) : $locale;
    }

    /**
     * @param string[] $terms
     */
    private static function quoteTerms(array $terms): string
    {
        return implode(', ', array_map(static fn (string $term): string => json_encode($term, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $terms));
    }
}
