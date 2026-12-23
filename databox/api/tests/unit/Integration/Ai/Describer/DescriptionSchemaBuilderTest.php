<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Ai\Describer;

use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\DateTimeAttributeType;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\GeoPointAttributeType;
use App\Attribute\Type\JsonAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Integration\Ai\Describer\DescriptionSchemaBuilder;
use App\Integration\Ai\Describer\DescriptionTarget;
use App\Integration\Ai\Describer\EntityShortlister;
use App\Integration\Ai\Describer\EntityVocabulary;
use App\Integration\Ai\Describer\EntityVocabularyProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class DescriptionSchemaBuilderTest extends TestCase
{
    /**
     * @var array<string, EntityVocabulary> by list name
     */
    private array $vocabularies = [];

    public function testTheTypesAndTheNullableValues(): void
    {
        $builder = $this->createBuilder();
        $targets = $builder->getTargets([
            self::definition('description', TextareaAttributeType::NAME, 'Describe the picture in two or three sentences'),
            self::definition('date', DateAttributeType::NAME, 'Try to guess the approximate date of the document'),
            self::definition('shot', DateTimeAttributeType::NAME, 'When it was shot'),
            self::definition('count', NumberAttributeType::NAME, 'Number of people'),
            self::definition('outdoor', BooleanAttributeType::NAME, 'Taken outdoors?'),
            self::definition('keywords', KeywordAttributeType::NAME, 'Five keywords', multiple: true),
        ], [], ['en', 'fr'], 'en', false);

        $this->assertSame(['description', 'date', 'shot', 'count', 'outdoor', 'keywords'], self::keys($targets));
        $schema = $builder->buildSchema($targets);

        $this->assertSame('object', $schema['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['description', 'date', 'shot', 'count', 'outdoor', 'keywords'], $schema['required']);
        $this->assertSame([['type' => 'string'], ['type' => 'null']], $schema['properties']['description']['anyOf']);
        $this->assertSame([['type' => 'string'], ['type' => 'null']], $schema['properties']['date']['anyOf']);
        $this->assertStringContainsString('YYYY-MM-DD', $schema['properties']['date']['description']);
        $this->assertStringContainsString('ISO 8601', $schema['properties']['shot']['description']);
        $this->assertSame([['type' => 'number'], ['type' => 'null']], $schema['properties']['count']['anyOf']);
        $this->assertSame([['type' => 'boolean'], ['type' => 'null']], $schema['properties']['outdoor']['anyOf']);
        $this->assertSame([['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'null']], $schema['properties']['keywords']['anyOf']);

        $description = $schema['properties']['description']['description'];
        $this->assertStringContainsString('Description', $description);
        $this->assertStringContainsString('Describe the picture in two or three sentences', $description);
        $this->assertStringContainsString('English', $description);

        $fields = $builder->buildFieldList($targets);
        $this->assertStringContainsString('"description": Description', $fields);
        $this->assertStringContainsString('Try to guess the approximate date of the document', $fields);
    }

    public function testTheLimitsAreDescribedInWords(): void
    {
        $title = self::definition('title', TextAttributeType::NAME, 'Give a title');
        $title->setMaxLength(100);
        $summary = self::definition('summary', TextareaAttributeType::NAME, 'Summarize');
        $summary->setMinLength(20);
        $summary->setMaxLength(500);
        $count = self::definition('count', NumberAttributeType::NAME, 'Count the people');
        $count->setMinValue(0);
        $rating = self::definition('rating', NumberAttributeType::NAME, 'Rate it');
        $rating->setMinValue(0.5);
        $rating->setMaxValue(5);
        $keywords = self::definition('keywords', KeywordAttributeType::NAME, 'Give keywords', multiple: true);
        $keywords->setMaxLength(30);
        $keywords->setMinEntries(2);
        $keywords->setMaxEntries(5);
        $tags = self::definition('tags', KeywordAttributeType::NAME, 'Give tags', multiple: true);
        $tags->setMinEntries(1);
        // Limits the type does not support are not described
        $date = self::definition('date', DateAttributeType::NAME, 'Shooting date');
        $date->setMaxLength(10);
        $date->setMinEntries(2);

        $builder = $this->createBuilder();
        $targets = $builder->getTargets([$title, $summary, $count, $rating, $keywords, $tags, $date], [], ['en'], 'en', false);
        $schema = $builder->buildSchema($targets);

        $this->assertStringContainsString('(text, written in English (en), 100 characters at most). Give a title', $schema['properties']['title']['description']);
        $this->assertStringContainsString(', between 20 and 500 characters). Summarize', $schema['properties']['summary']['description']);
        $this->assertStringContainsString('(a number, 0 at least). Count the people', $schema['properties']['count']['description']);
        $this->assertStringContainsString('(a number, between 0.5 and 5). Rate it', $schema['properties']['rating']['description']);
        $this->assertStringContainsString(', each value 30 characters at most, between 2 and 5 values). Give keywords', $schema['properties']['keywords']['description']);
        $this->assertStringContainsString(', 1 value at least). Give tags', $schema['properties']['tags']['description']);
        $this->assertStringContainsString('(a date formatted YYYY-MM-DD). Shooting date', $schema['properties']['date']['description']);
        $this->assertStringContainsString('100 characters at most', $builder->buildFieldList($targets));

        // Not as JSON Schema keywords, which some providers refuse
        $encoded = json_encode($schema, JSON_THROW_ON_ERROR);
        foreach (['maxLength', 'minLength', 'minimum', 'maximum', 'minItems', 'maxItems'] as $keyword) {
            $this->assertStringNotContainsString($keyword, $encoded);
        }
    }

    public function testATranslatableAttributeIsAskedInEachLocale(): void
    {
        $builder = $this->createBuilder();
        $targets = $builder->getTargets([
            self::definition('description', TextareaAttributeType::NAME, 'Describe it', translatable: true),
            self::definition('credit', TextareaAttributeType::NAME, 'Credit line'),
        ], [], ['en', 'fr'], 'de', false);

        $this->assertSame(['description__en', 'description__fr', 'credit'], self::keys($targets));
        $this->assertSame('en', $targets[0]->locale);
        $this->assertSame('fr', $targets[1]->locale);
        $this->assertSame('fr', $targets[1]->language);
        $this->assertNull($targets[2]->locale);
        $this->assertSame('de', $targets[2]->language);

        $schema = $builder->buildSchema($targets);
        $this->assertStringContainsString('French', $schema['properties']['description__fr']['description']);
        $this->assertStringContainsString('German', $schema['properties']['credit']['description']);
    }

    public function testTheIneligibleAttributesAreIgnored(): void
    {
        $disabled = self::definition('disabled', TextareaAttributeType::NAME, 'Prompt');
        $disabled->setEnabled(false);
        $readOnly = self::definition('readonly', TextareaAttributeType::NAME, 'Prompt');
        $readOnly->setEditable(false);

        $targets = $this->createBuilder()->getTargets([
            self::definition('nopprompt', TextareaAttributeType::NAME, null),
            self::definition('position', GeoPointAttributeType::NAME, 'Where it was shot'),
            self::definition('data', JsonAttributeType::NAME, 'Some JSON'),
            $disabled,
            $readOnly,
            self::definition('description', TextareaAttributeType::NAME, 'Describe it'),
        ], [], ['en'], 'en', false);

        $this->assertSame(['description'], self::keys($targets));
    }

    public function testTheAttributesCanBeRestricted(): void
    {
        $targets = $this->createBuilder()->getTargets([
            self::definition('description', TextareaAttributeType::NAME, 'Describe it'),
            self::definition('alt', TextareaAttributeType::NAME, 'Alternative text'),
            self::definition('summary', TextareaAttributeType::NAME, 'Summary'),
        ], ['alt', 'summary'], ['en'], 'en', false);

        $this->assertSame(['alt', 'summary'], self::keys($targets));
    }

    public function testAnEntityListIsAStrictEnumWhenNewTermsAreRefused(): void
    {
        $this->addVocabulary('Colors', ['Red' => ['fr' => 'Rouge'], 'Green' => [], 'Blue' => []], allowNew: false);
        $definition = self::definition('color', EntityAttributeType::NAME, 'Main color', multiple: true, list: 'Colors');

        $builder = $this->createBuilder();
        $targets = $builder->getTargets([$definition], [], ['en', 'fr'], 'fr', true);

        $this->assertSame(['color'], self::keys($targets));
        $this->assertNull($targets[0]->locale);
        $schema = $builder->buildSchema($targets);
        $this->assertSame([
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['Rouge', 'Green', 'Blue']]],
            ['type' => 'null'],
        ], $schema['properties']['color']['anyOf']);
        $this->assertStringContainsString('Allowed values only: "Rouge", "Green", "Blue"', $builder->buildFieldList($targets));
    }

    public function testAnEntityListAcceptingNewTermsIsAFreeString(): void
    {
        $this->addVocabulary('Subjects', ['Landscape' => [], 'Portrait' => []], allowNew: true);
        $definition = self::definition('subject', EntityAttributeType::NAME, 'Subject', list: 'Subjects');

        $builder = $this->createBuilder();
        $targets = $builder->getTargets([$definition], [], ['en'], 'en', true);

        $schema = $builder->buildSchema($targets);
        $this->assertSame([['type' => 'string'], ['type' => 'null']], $schema['properties']['subject']['anyOf']);
        $this->assertStringContainsString('Prefer one of the existing terms: "Landscape", "Portrait"', $builder->buildFieldList($targets));
    }

    public function testAnOverflowingEntityListIsIgnored(): void
    {
        $terms = [];
        for ($i = 0; $i <= EntityVocabulary::MAX_TERMS; ++$i) {
            $terms['Term '.$i] = [];
        }
        $this->addVocabulary('Huge', $terms, allowNew: false);

        $targets = $this->createBuilder()->getTargets([
            self::definition('tags', EntityAttributeType::NAME, 'Tags', multiple: true, list: 'Huge'),
            self::definition('description', TextareaAttributeType::NAME, 'Describe it'),
        ], [], ['en'], 'en', false);

        $this->assertSame(['description'], self::keys($targets));
    }

    public function testCandidatesAreAskedForAnOverflowingEntityListOnRequest(): void
    {
        $this->addVocabulary('Huge', self::terms(EntityVocabulary::MAX_TERMS + 1), allowNew: false);
        $definition = self::definition('tag', EntityAttributeType::NAME, 'Tag', list: 'Huge');

        $builder = $this->createBuilder(EntityShortlister::MAX_TERMS);
        $targets = $builder->getTargets([$definition], [], ['en'], 'en', false, true);

        $this->assertSame(['tag'], self::keys($targets));
        $this->assertTrue($targets[0]->candidates);
        $this->assertSame([
            ['type' => 'array', 'items' => ['type' => 'string']],
            ['type' => 'null'],
        ], $builder->buildSchema($targets)['properties']['tag']['anyOf']);
        $fields = $builder->buildFieldList($targets);
        $this->assertStringContainsString('a list of at most 15 candidate terms', $fields);
        $this->assertStringNotContainsString('"Term 1"', $fields);

        $this->assertSame([], $this->createBuilder(EntityShortlister::MAX_TERMS + 1)->getTargets([$definition], [], ['en'], 'en', false, true), 'Too large to be read');
    }

    public function testAnEnumBeyondTheLimitsOfTheProvidersIsAFreeString(): void
    {
        $this->addVocabulary('Short', self::terms(300), allowNew: false);
        $this->addVocabulary('Long', self::terms(300, str_repeat('x', 50)), allowNew: false);
        $this->addVocabulary('Few', self::terms(250, str_repeat('x', 80)), allowNew: false);

        $builder = $this->createBuilder();
        $targets = $builder->getTargets([
            self::definition('short', EntityAttributeType::NAME, 'Tag', list: 'Short'),
            self::definition('long', EntityAttributeType::NAME, 'Tag', list: 'Long'),
            self::definition('few', EntityAttributeType::NAME, 'Tag', list: 'Few'),
        ], [], ['en'], 'en', false);
        $properties = $builder->buildSchema($targets)['properties'];

        $this->assertCount(300, $properties['short']['anyOf'][0]['enum']);
        $this->assertSame(['type' => 'string'], $properties['long']['anyOf'][0]);
        $this->assertCount(250, $properties['few']['anyOf'][0]['enum']);
        $this->assertStringContainsString('Allowed values only: "'.str_repeat('x', 50).'Term 0"', $builder->buildFieldList($targets), 'The terms are still listed');
    }

    public function testTheEnumValuesOfTheSchemaAreLimitedAsAWhole(): void
    {
        $definitions = [];
        foreach (['a', 'b', 'c'] as $slug) {
            $this->addVocabulary($slug, self::terms(400), allowNew: false);
            $definitions[] = self::definition($slug, EntityAttributeType::NAME, 'Tag', list: $slug);
        }

        $builder = $this->createBuilder();
        $properties = $builder->buildSchema($builder->getTargets($definitions, [], ['en'], 'en', false))['properties'];

        $this->assertArrayHasKey('enum', $properties['a']['anyOf'][0]);
        $this->assertArrayHasKey('enum', $properties['b']['anyOf'][0]);
        $this->assertSame(['type' => 'string'], $properties['c']['anyOf'][0]);
    }

    public function testAnEmptyEntityListRefusingNewTermsIsIgnored(): void
    {
        $this->addVocabulary('Empty', [], allowNew: false);

        $targets = $this->createBuilder()->getTargets([
            self::definition('tags', EntityAttributeType::NAME, 'Tags', multiple: true, list: 'Empty'),
        ], [], ['en'], 'en', false);

        $this->assertSame([], $targets);
    }

    /**
     * @param array<string, array<string, string>> $terms value => translations
     */
    private function addVocabulary(string $name, array $terms, bool $allowNew): void
    {
        $list = new EntityList();
        $list->setName($name);

        $entities = [];
        foreach ($terms as $value => $translations) {
            $entity = new AttributeEntity();
            $entity->setValue($value);
            $entity->setTranslations($translations ?: null);
            $entities[] = $entity;
        }

        $this->vocabularies[$name] = new EntityVocabulary($list, 'fr', $entities, [], $allowNew);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function terms(int $count, string $prefix = ''): array
    {
        $terms = [];
        for ($i = 0; $i < $count; ++$i) {
            $terms[$prefix.'Term '.$i] = [];
        }

        return $terms;
    }

    private function createBuilder(int $termCount = 0): DescriptionSchemaBuilder
    {
        $provider = $this->createStub(EntityVocabularyProvider::class);
        $provider->method('load')->willReturnCallback(fn (EntityList $list): EntityVocabulary => $this->vocabularies[$list->getName()]);
        $provider->method('countTerms')->willReturn($termCount);

        return new DescriptionSchemaBuilder($provider, new NullLogger());
    }

    private static function definition(string $slug, string $type, ?string $prompt, bool $multiple = false, bool $translatable = false, ?string $list = null): AttributeDefinition
    {
        $definition = new AttributeDefinition();
        $definition->setName(ucfirst($slug));
        $definition->setSlug($slug);
        $definition->setType($type);
        $definition->setMultiple($multiple);
        $definition->setTranslatable($translatable);
        $definition->setAiPrompt($prompt);
        if (null !== $list) {
            $entityList = new EntityList();
            $entityList->setName($list);
            $definition->setEntityList($entityList);
        }

        return $definition;
    }

    /**
     * @param DescriptionTarget[] $targets
     *
     * @return string[]
     */
    private static function keys(array $targets): array
    {
        return array_map(static fn (DescriptionTarget $target): string => $target->key, $targets);
    }
}
