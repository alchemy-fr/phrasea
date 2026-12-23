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

    /**
     * Described types whose definition can bound the length of the values
     * ({@see \App\Attribute\Type\AttributeTypeInterface::supportsLengthLimits()}).
     */
    private const array LENGTH_LIMITED_TYPES = [
        TextAttributeType::NAME,
        TextareaAttributeType::NAME,
        KeywordAttributeType::NAME,
    ];

    /**
     * Free terms asked for a list too large to be offered.
     */
    final public const int MAX_CANDIDATES = 15;

    private const string LOCALE_SEPARATOR = '__';

    /**
     * Limits of the structured outputs of OpenAI: the values of an enum of more than 250 ones hold 15,000 characters
     * at most, and a schema 1,000 enum values and 120,000 characters, the names of the properties included.
     *
     * @see https://developers.openai.com/api/docs/guides/structured-outputs
     */
    private const int LARGE_ENUM_VALUES = 250;
    private const int LARGE_ENUM_MAX_LENGTH = 15_000;
    private const int SCHEMA_MAX_ENUM_VALUES = 1_000;
    private const int SCHEMA_MAX_ENUM_LENGTH = 100_000;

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
     * @param bool                  $largeLists     whether the lists too large to be offered are described, from candidate terms
     *
     * @return DescriptionTarget[]
     */
    public function getTargets(array $definitions, array $restrictSlugs, array $locales, string $language, bool $createEntities, bool $largeLists = false): array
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
                if (null !== $target = $this->getEntityTarget($definition, $language, $createEntities, $largeLists)) {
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

    private function getEntityTarget(AttributeDefinition $definition, string $language, bool $createEntities, bool $largeLists): ?DescriptionTarget
    {
        $list = $definition->getEntityList();
        if (null === $list) {
            return null;
        }

        $vocabulary = $this->vocabularyProvider->load($list, $language, $createEntities, $definition);
        if ($vocabulary->isOverflowing()) {
            if ($largeLists) {
                $count = $this->vocabularyProvider->countTerms($list, $definition);
                if ($count <= EntityShortlister::MAX_TERMS) {
                    return new DescriptionTarget($definition, (string) $definition->getSlug(), $language, null, $vocabulary, candidates: true);
                }
                $this->logger->warning(sprintf('AI describer: the entity list "%s" of attribute "%s" has %d terms, more than %d, the attribute is not described', $list->getName(), $definition->getSlug(), $count, EntityShortlister::MAX_TERMS));

                return null;
            }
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
        $enumValues = $enumLength = 0;
        foreach ($targets as $target) {
            $value = self::getValueSchema($target, $enumValues, $enumLength);
            if ($target->candidates || $target->isMultiple()) {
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
            if ($target->candidates) {
                $line .= ' Give short terms, the most relevant first, as they could be named in a thesaurus.';
            } elseif (null !== $vocabulary = $target->vocabulary) {
                $terms = self::quoteTerms($vocabulary->getTerms());
                if ($vocabulary->isAllowNew()) {
                    $line .= '' !== $terms ? sprintf(' Prefer one of the existing terms: %s; give a new term only when none fits.', $terms) : ' Give short terms.';
                } else {
                    $line .= sprintf(' Allowed values only: %s.', $terms);
                }
                if ($vocabulary->isHierarchical()) {
                    $line .= ' The terms are written with their path, from the broadest to the narrowest: answer the whole path of the most precise term that applies, and do not repeat its ancestors.';
                    if ($vocabulary->isAllowNew()) {
                        $line .= ' Write a new term alone, without a path.';
                    }
                }
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * @param int $enumValues number of enum values of the schema so far
     * @param int $enumLength characters of these values
     *
     * @return array<string, mixed>
     */
    private static function getValueSchema(DescriptionTarget $target, int &$enumValues, int &$enumLength): array
    {
        $vocabulary = $target->vocabulary;
        if (null !== $vocabulary && !$target->candidates && !$vocabulary->isAllowNew()) {
            $terms = $vocabulary->getTerms();
            $count = count($terms);
            $length = array_sum(array_map(mb_strlen(...), $terms));
            // Beyond the limits, the terms are only listed in the user message: an answer out of the list is ignored
            if (($count > self::LARGE_ENUM_VALUES && $length > self::LARGE_ENUM_MAX_LENGTH)
                || $enumValues + $count > self::SCHEMA_MAX_ENUM_VALUES
                || $enumLength + $length > self::SCHEMA_MAX_ENUM_LENGTH) {
                return ['type' => 'string'];
            }
            $enumValues += $count;
            $enumLength += $length;

            return [
                'type' => 'string',
                'enum' => $terms,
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
        if ($target->candidates) {
            $format = sprintf('a list of at most %d candidate terms', self::MAX_CANDIDATES);
        } elseif ($target->isMultiple()) {
            $format = sprintf('a list of values, each one %s', $format);
        }

        $language = in_array($target->getType(), [NumberAttributeType::NAME, BooleanAttributeType::NAME, DateAttributeType::NAME, DateTimeAttributeType::NAME], true)
            ? ''
            : sprintf(', written in %s', self::getLanguageName($target->language));

        return sprintf('%s (%s%s%s). %s', $definition->getName(), $format, $language, self::describeLimits($target), trim((string) $definition->getAiPrompt()));
    }

    /**
     * The limits of the definition, in words: not every provider accepts their JSON Schema keywords.
     */
    private static function describeLimits(DescriptionTarget $target): string
    {
        $definition = $target->definition;
        $isMultiple = !$target->candidates && $target->isMultiple();
        $limits = [];

        $bounds = match (true) {
            in_array($target->getType(), self::LENGTH_LIMITED_TYPES, true) => self::describeBounds($definition->getMinLength(), $definition->getMaxLength(), 'character'),
            NumberAttributeType::NAME === $target->getType() => self::describeBounds($definition->getMinValue(), $definition->getMaxValue()),
            default => null,
        };
        if (null !== $bounds) {
            $limits[] = ($isMultiple ? 'each value ' : '').$bounds;
        }
        if ($isMultiple && null !== $bounds = self::describeBounds($definition->getMinEntries(), $definition->getMaxEntries(), 'value')) {
            $limits[] = $bounds;
        }

        return [] !== $limits ? ', '.implode(', ', $limits) : '';
    }

    /**
     * @param string|null $unit what is counted, in the singular
     */
    private static function describeBounds(int|float|null $min, int|float|null $max, ?string $unit = null): ?string
    {
        return match (true) {
            null !== $min && null !== $max => sprintf('between %s and %s', self::formatBound($min), self::formatBound($max, $unit, true)),
            null !== $min => sprintf('%s at least', self::formatBound($min, $unit)),
            null !== $max => sprintf('%s at most', self::formatBound($max, $unit)),
            default => null,
        };
    }

    private static function formatBound(int|float $bound, ?string $unit = null, bool $plural = false): string
    {
        $number = (string) (floor($bound) === (float) $bound && abs($bound) < 1e15 ? (int) $bound : $bound);
        if (null === $unit) {
            return $number;
        }

        return sprintf('%s %s%s', $number, $unit, $plural || 1 != $bound ? 's' : '');
    }

    private static function getLanguageName(string $locale): string
    {
        $name = (string) \Locale::getDisplayName($locale, 'en');

        return '' !== $name && $name !== $locale ? sprintf('%s (%s)', $name, $locale) : $locale;
    }

    /**
     * @param string[] $terms
     */
    private static function quoteTerms(array $terms): string
    {
        return implode(', ', array_map(static fn (string $term): string => json_encode($term, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $terms));
    }
}
