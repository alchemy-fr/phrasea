<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * The fixed part of the dataset: workspace, users, policies, renditions, entity lists,
 * attribute definitions and the collection tree, with their ids.
 *
 * It is a pure function of the configuration: the header writer, every part worker and the
 * footer writer build the same one, which is how the rows of an asset reference rows
 * written by another process.
 */
final class Skeleton
{
    public const int FAMILY_IMAGE = 1;
    public const int FAMILY_VIDEO = 2;
    public const int FAMILY_DOCUMENT = 4;
    public const int FAMILY_AUDIO = 8;
    public const int FAMILY_ANY = 15;

    public const int TARGET_ASSET = 1;
    public const int TARGET_STORY = 2;
    public const int TARGET_BOTH = 3;

    public const array GROUP_ROLES = ['admins', 'editors', 'contributors', 'readers', 'press', 'marketing', 'legal', 'external'];

    public const array RENDITION_KEYS = ['source', 'main', 'preview', 'thumbnail', 'animatedThumbnail', 'storyContactSheet'];

    private const array ROOT_COLLECTIONS = ['Press', 'Archive', 'Marketing', 'Products', 'Events', 'Corporate', 'Legal', 'Partners', 'Editorial', 'Video library', 'Inbox', 'Discarded'];

    /**
     * Root collection whose branch is in the trash.
     */
    public const int TRASHED_ROOT = 11;

    private const array CATEGORIES = [
        ['Portrait', 'Portrait', 'Porträt'], ['Landscape', 'Paysage', 'Landschaft'], ['Architecture', 'Architecture', 'Architektur'], ['Wildlife', 'Faune', 'Tierwelt'],
        ['Sport', 'Sport', 'Sport'], ['Politics', 'Politique', 'Politik'], ['Culture', 'Culture', 'Kultur'], ['Science', 'Science', 'Wissenschaft'],
        ['Economy', 'Économie', 'Wirtschaft'], ['Travel', 'Voyage', 'Reise'], ['Food', 'Gastronomie', 'Essen'], ['Fashion', 'Mode', 'Mode'],
        ['Health', 'Santé', 'Gesundheit'], ['Education', 'Éducation', 'Bildung'], ['Industry', 'Industrie', 'Industrie'], ['Agriculture', 'Agriculture', 'Landwirtschaft'],
        ['Transport', 'Transport', 'Verkehr'], ['Energy', 'Énergie', 'Energie'], ['Environment', 'Environnement', 'Umwelt'], ['Technology', 'Technologie', 'Technologie'],
        ['Music', 'Musique', 'Musik'], ['Cinema', 'Cinéma', 'Kino'], ['Heritage', 'Patrimoine', 'Kulturerbe'], ['Society', 'Société', 'Gesellschaft'],
    ];

    private const array MOODS = [['Joyful', '😀'], ['Calm', '😌'], ['Dramatic', '🎭'], ['Melancholic', '🌧️'], ['Energetic', '⚡'], ['Mysterious', '🌫️'], ['Romantic', '🌹'], ['Festive', '🎉'], ['Serious', null], ['Playful', '🎈'], ['Tense', null], ['Dreamy', '🌙'], ['Nostalgic', null], ['Warm', '🔥'], ['Cold', '❄️'], ['Neutral', null]];

    private const array COLORS = ['#C62828', '#AD1457', '#6A1B9A', '#4527A0', '#283593', '#1565C0', '#0277BD', '#00838F', '#00695C', '#2E7D32', '#558B2F', '#9E9D24', '#F9A825', '#FF8F00', '#EF6C00', '#D84315', '#4E342E', '#424242', '#37474F', '#000000'];

    public readonly string $workspaceId;
    public readonly string $ownerId;

    /** @var list<string> */
    public readonly array $userIds;

    /** @var list<string> */
    public readonly array $groupIds;

    /** @var array<string, string> role => group id */
    public array $groupByRole = [];

    /** @var array<string, array{id: string, name: string, public: bool, editable: bool}> */
    public array $attributePolicies = [];

    /** @var array<string, array{id: string, name: string, public: bool, editable: bool}> */
    public array $renditionPolicies = [];

    /** @var array<string, string> key => rendition definition id */
    public array $renditions = [];

    /** @var array<string, string> key => workspace integration id */
    public array $integrations = [];

    /** @var array<string, array{id: string, name: string, options: array<string, bool>, owner: ?string, entities: list<array<string, mixed>>}> */
    public array $entityLists = [];

    /** @var array<string, list<string>> list key => ids of the entities attribute values may reference */
    public array $entityIds = [];

    /** @var list<array<string, mixed>> */
    public array $definitions = [];

    /** @var list<array{id: string, parent: ?int, depth: int, name: string, privacy: int, owner: string, deleted: bool, start: int, end: int, key: ?string, translations: ?array<string, array<string, string>>}> */
    public array $collections = [];

    private function __construct(public readonly DatasetConfig $config, public readonly Ids $ids)
    {
        $this->workspaceId = $ids->nextOf(Ids::WORKSPACE);
        $this->userIds = array_column($config->users, 'id');
        $this->groupIds = array_column($config->groups, 'id');
        $this->ownerId = $this->userIds[0];
    }

    public static function build(DatasetConfig $config): self
    {
        mt_srand($config->seed);
        $skeleton = new self($config, new Ids($config->seed));
        foreach (self::GROUP_ROLES as $i => $role) {
            $skeleton->groupByRole[$role] = $skeleton->groupIds[$i % count($skeleton->groupIds)];
        }
        $skeleton->buildPoliciesAndRenditions();
        $skeleton->buildEntityLists();
        $skeleton->buildDefinitions();
        $skeleton->buildCollections();

        return $skeleton;
    }

    public function user(int $index): string
    {
        return $this->userIds[$index % count($this->userIds)];
    }

    /**
     * Creation date of an asset: the dates grow with the index over the whole span.
     */
    public function timeOf(int $assetIndex): int
    {
        $start = $this->config->startAt();

        return $start + intdiv($assetIndex * ($this->config->endAt - $start - 86400), $this->config->assets);
    }

    public function assetId(int $index): string
    {
        return $this->ids->id(Ids::ASSET, $index);
    }

    public function sourceFileId(int $index): string
    {
        return $this->ids->id(Ids::FILE, $index);
    }

    public function isStory(int $index): bool
    {
        return 0 === $index % $this->config->storyEvery;
    }

    /**
     * Number of assets following a story that belong to it.
     */
    public function storySize(int $storyIndex): int
    {
        return 3 + (crc32('story'.$storyIndex) % 10);
    }

    /**
     * Family of the source file of an asset.
     */
    public function familyOf(int $index): int
    {
        $roll = crc32($this->config->seed.':f:'.$index) % 100;

        return match (true) {
            $roll < 70 => self::FAMILY_IMAGE,
            $roll < 82 => self::FAMILY_VIDEO,
            $roll < 94 => self::FAMILY_DOCUMENT,
            default => self::FAMILY_AUDIO,
        };
    }

    private function buildPoliciesAndRenditions(): void
    {
        foreach ([
            'public' => ['Public', true, true],
            'internal' => ['Internal', false, true],
            'confidential' => ['Confidential', false, true],
            'readonly' => ['Read only', true, false],
        ] as $key => [$name, $public, $editable]) {
            $this->attributePolicies[$key] = ['id' => $this->ids->next('attribute_policy'), 'name' => $name, 'public' => $public, 'editable' => $editable];
        }
        foreach ([
            'public' => ['Public', true, true],
            'originals' => ['Originals', false, true],
            'locked' => ['Locked', true, false],
        ] as $key => [$name, $public, $editable]) {
            $this->renditionPolicies[$key] = ['id' => $this->ids->next('rendition_policy'), 'name' => $name, 'public' => $public, 'editable' => $editable];
        }
        foreach ([...self::RENDITION_KEYS, 'print', 'legacy'] as $key) {
            $this->renditions[$key] = $this->ids->next('rendition_definition');
        }
        foreach (['contentCheck', 'readMetadata', 'rendition', 'fileAnalyzer', 'baseRenditions', 'webhook', 'watermark', 'blurhash', 'disabled', 'global'] as $key) {
            $this->integrations[$key] = $this->ids->next('workspace_integration');
        }
    }

    private function buildEntityLists(): void
    {
        $vocabulary = Vocabulary::get();

        $categories = [];
        foreach (self::CATEGORIES as $i => [$en, $fr, $de]) {
            $categories[] = ['value' => $en, 'translations' => ['fr' => $fr, 'de' => $de], 'data' => ['c' => self::COLORS[$i % count(self::COLORS)]]];
        }
        $this->addList('categories', 'Categories', ['wc' => true, 'wt' => true], $categories);

        // Emojis are optional in the list: some entities have none
        $this->addList('moods', 'Moods', ['we' => true], array_map(static fn (array $mood): array => [
            'value' => $mood[0],
            'data' => null !== $mood[1] ? ['e' => $mood[1]] : null,
        ], self::MOODS));

        $subjects = [];
        $addSubjects = function (?int $parent, int $depth) use (&$addSubjects, &$subjects, $vocabulary): void {
            $count = [8, 5, 4, 3][$depth];
            for ($i = 0; $i < $count; ++$i) {
                $index = count($subjects);
                // A placeholder only groups its children: it is never the value of an attribute
                $placeholder = 1 === $depth && 4 === $i;
                $word = ucfirst($vocabulary->keywords[($index * 7) % count($vocabulary->keywords)]);
                $subjects[] = [
                    'value' => $placeholder ? '—' : $word.(0 === $depth ? '' : ' '.$vocabulary->keywords[($index * 11 + 3) % count($vocabulary->keywords)]),
                    'parent' => $parent,
                    'depth' => $depth,
                    'placeholder' => $placeholder,
                    'translations' => 0 === $index % 3 ? ['fr' => $word.' (fr)', 'de' => $word.' (de)'] : null,
                    'synonyms' => 0 === $index % 4 ? ['en' => [$vocabulary->keywords[($index * 5 + 1) % 500], $vocabulary->keywords[($index * 3 + 2) % 500]], 'fr' => [$vocabulary->keywords[($index * 9) % 500]]] : null,
                ];
                if ($depth < 3) {
                    $addSubjects($index, $depth + 1);
                }
            }
        };
        $addSubjects(null, 0);
        $this->addList('subjects', 'Subjects', ['h' => true, 'ws' => true, 'wt' => true], $subjects);

        $people = [];
        foreach (array_slice($vocabulary->people, 0, 300) as $i => $name) {
            $people[] = [
                'value' => $name,
                // Open list: new values wait for approval, some were turned down
                'status' => match (true) {
                    0 === $i % 20 => 2,
                    0 === $i % 10 => 1,
                    default => 0,
                },
                'creator' => 0 === $i % 10 ? $this->user($i) : null,
                'note' => 0 === $i % 25 ? 'Homonym, see external reference' : null,
                'external_id' => 0 === $i % 3 ? 'P-'.(10000 + $i) : null,
                'image' => $i < 24 ? ($i % 2 ? 'svg' : 'file') : null,
            ];
        }
        $this->addList('people', 'People', ['wi' => true, 'nv' => true, 'av' => true], $people);

        $brands = [];
        $brandCount = min(50000, 500 + intdiv($this->config->assets, 200));
        for ($i = 0; $i < $brandCount; ++$i) {
            $brands[] = ['value' => ucfirst($vocabulary->keywords[$i % count($vocabulary->keywords)]).' '.strtoupper(base_convert((string) (46656 + $i), 10, 36))];
        }
        $this->addList('brands', 'Brands', [], $brands);

        $tags = [];
        for ($i = 0; $i < 60; ++$i) {
            $word = $vocabulary->keywords[100 + $i * 3];
            $tags[] = ['value' => $word, 'translations' => 0 === $i % 2 ? ['fr' => $word.'-fr'] : null, 'data' => 0 === $i % 4 ? null : ['c' => self::COLORS[$i % count(self::COLORS)]]];
        }
        $this->addList('tags', 'Tags', ['wc' => true, 'wt' => true], $tags);

        $this->addList('empty', 'Empty list', [], []);
        $this->addList('picks', 'Personal picks', ['nv' => true], array_map(static fn (int $i): array => ['value' => 'Pick '.$i, 'data' => ['e' => '⭐', 'c' => self::COLORS[$i]]], range(1, 10)), $this->user(2));
    }

    /**
     * @param array<string, bool>        $options
     * @param list<array<string, mixed>> $entities
     */
    private function addList(string $key, string $name, array $options, array $entities, ?string $owner = null): void
    {
        $ids = [];
        foreach ($entities as $position => &$entity) {
            $entity += ['parent' => null, 'depth' => 0, 'placeholder' => false, 'status' => 0, 'translations' => null, 'synonyms' => null, 'data' => null, 'creator' => null, 'note' => null, 'external_id' => null, 'image' => null];
            $entity['id'] = $this->ids->nextOf(Ids::ATTRIBUTE_ENTITY);
            $entity['position'] = $position;
            if (0 === $entity['status'] && !$entity['placeholder']) {
                $ids[] = $entity['id'];
            }
        }
        unset($entity);

        $this->entityLists[$key] = ['id' => $this->ids->next('entity_list'), 'name' => $name, 'options' => $options, 'owner' => $owner, 'entities' => $entities];
        $this->entityIds[$key] = $ids;
    }

    private function buildDefinitions(): void
    {
        $image = self::FAMILY_IMAGE;
        $timed = self::FAMILY_VIDEO | self::FAMILY_AUDIO;
        $lean = DatasetConfig::TIER_LEAN;
        $standard = DatasetConfig::TIER_STANDARD;
        $rich = DatasetConfig::TIER_RICH;

        // Core: the definitions every preset fills
        $this->define('Name', 'text', 'title', $lean, 1000, ['slug' => 'name', 'fillFromName' => true, 'namePriority' => 0, 'suggest' => true, 'sortable' => true, 'searchBoost' => 5]);
        $this->define('Keywords', 'keyword', 'keywords', $lean, 900, ['multiple' => true, 'facet' => true, 'suggest' => true, 'origin' => 3, 'readFromMetadata' => ['IPTC:Keywords', 'XMP-dc:Subject'], 'writeMetadata' => ['IPTC:Keywords'], 'writeRenditions' => ['main']]);
        $this->define('Category', 'entity', 'entity', $lean, 950, ['list' => 'categories', 'facet' => true]);
        $this->define('Shot date', 'date_time', 'shotDate', $lean, 850, ['sortable' => true, 'facet' => true, 'origin' => 3, 'target' => self::TARGET_ASSET, 'readFromMetadata' => ['ExifIFD:DateTimeOriginal', 'XMP-xmp:CreateDate']]);
        $this->define('Description', 'textarea', 'longText', $lean, 800, ['translatable' => true, 'labels' => ['phraseanet:indexable' => true], 'translations' => ['name' => ['fr' => 'Description', 'de' => 'Beschreibung']]]);
        $this->define('Rating', 'number', 'rating', $lean, 600, ['facet' => true, 'sortable' => true]);

        $this->define('Subjects', 'entity', 'entity', $standard, 600, ['list' => 'subjects', 'multiple' => true, 'max' => 4, 'facet' => true, 'options' => ['hierarchy-depth-min' => 1, 'hierarchy-depth-max' => 3]]);
        $this->define('People', 'entity', 'entity', $standard, 250, ['list' => 'people', 'multiple' => true, 'max' => 3, 'facet' => true, 'suggest' => true, 'options' => ['annotations' => true], 'annotations' => true]);
        $this->define('Country', 'keyword', 'country', $standard, 700, ['facet' => true]);
        $this->define('City', 'text', 'city', $standard, 600, ['suggest' => true, 'origin' => 3, 'readFromMetadata' => ['IPTC:City']]);
        $this->define('Location', 'geo_point', 'geo', $standard, 400, ['facet' => true, 'origin' => 3, 'target' => self::TARGET_ASSET, 'readFromMetadata' => ['Composite:GPSPosition']]);
        $this->define('Credit', 'keyword', 'credit', $standard, 700, ['facet' => true, 'suggest' => true, 'origin' => 3, 'readFromMetadata' => ['IPTC:By-line', 'IFD0:Artist']]);
        $this->define('Copyright', 'text', 'shortText', $standard, 500, ['policy' => 'internal', 'writeMetadata' => ['IPTC:CopyrightNotice']]);
        $this->define('Validated', 'boolean', 'boolean', $standard, 700, ['facet' => true]);
        $this->define('Publication date', 'date', 'date', $standard, 400, ['sortable' => true, 'facet' => true]);
        $this->define('Duration', 'duration', 'duration', $standard, 950, ['sortable' => true, 'families' => $timed, 'target' => self::TARGET_ASSET, 'origin' => 3, 'policy' => 'readonly', 'initialValues' => ['_' => '{{ file.metadata(\'Composite:Duration\').value }}']]);
        $this->define('File weight', 'filesize', 'filesize', $standard, 500, ['sortable' => true, 'target' => self::TARGET_ASSET, 'origin' => 3, 'policy' => 'readonly']);
        $this->define('Colors', 'color', 'color', $standard, 300, ['multiple' => true, 'max' => 3, 'families' => $image]);
        $this->define('Reference', 'id', 'reference', $standard, 800, ['key' => 'reference']);
        $this->define('Headline', 'text', 'title', $standard, 300, ['translatable' => true, 'namePriority' => 1, 'suggest' => true]);
        $this->define('Mood', 'entity', 'entity', $standard, 300, ['list' => 'moods', 'facet' => true]);
        $this->define('Brand', 'entity', 'entity', $standard, 350, ['list' => 'brands', 'facet' => true, 'suggest' => true]);
        $this->define('Tags', 'entity', 'entity', $standard, 500, ['list' => 'tags', 'multiple' => true, 'max' => 5, 'facet' => true, 'key' => 'tags']);
        $this->define('Source', 'keyword', 'pool', $standard, 500, ['facet' => true, 'pool' => Vocabulary::AGENCIES]);
        $this->define('Orientation', 'keyword', 'pool', $standard, 800, ['facet' => true, 'families' => $image, 'target' => self::TARGET_ASSET, 'pool' => ['landscape', 'portrait', 'square'], 'editable' => false]);
        $this->define('Width', 'number', 'width', $standard, 700, ['sortable' => true, 'families' => $image | self::FAMILY_VIDEO, 'target' => self::TARGET_ASSET, 'origin' => 3, 'readFromMetadata' => ['File:ImageWidth', 'QuickTime:ImageWidth']]);
        $this->define('Height', 'number', 'height', $standard, 700, ['sortable' => true, 'families' => $image | self::FAMILY_VIDEO, 'target' => self::TARGET_ASSET, 'origin' => 3, 'readFromMetadata' => ['File:ImageHeight', 'QuickTime:ImageHeight']]);

        $this->define('Notes', 'html', 'html', $rich, 250, ['translatable' => true, 'facet' => false]);
        $this->define('Subtitles', 'web_vtt', 'vtt', $rich, 400, ['translatable' => true, 'families' => $timed, 'target' => self::TARGET_ASSET, 'origin' => 0, 'aiPrompt' => 'Transcribe the audio track']);
        $this->define('Technical data', 'json', 'json', $rich, 200, ['searchable' => false]);
        $this->define('Embed code', 'code', 'code', $rich, 100, ['searchable' => false]);
        $this->define('Origin IP', 'ip', 'ip', $rich, 300, ['facet' => true]);
        $this->define('Sensitivity', 'privacy', 'privacy', $rich, 200, ['facet' => true]);
        $this->define('Legal note', 'textarea', 'longText', $rich, 150, ['policy' => 'confidential']);
        $this->define('Internal comment', 'text', 'shortText', $rich, 200, ['policy' => 'internal', 'searchable' => false]);
        $this->define('Archived flag', 'boolean', 'boolean', $rich, 100, ['enabled' => false]);
        $this->define('Legacy number', 'number', 'legacyNumber', $rich, 100, ['allowInvalid' => true, 'editable' => false]);
        $this->define('Story theme', 'keyword', 'pool', $standard, 800, ['target' => self::TARGET_STORY, 'facet' => true, 'pool' => ['report', 'portfolio', 'campaign', 'event', 'series', 'dossier']]);
        $this->define('Story summary', 'textarea', 'longText', $standard, 700, ['target' => self::TARGET_STORY, 'translatable' => true]);
        $this->define('Camera', 'keyword', 'camera', $rich, 600, ['facet' => true, 'families' => $image, 'target' => self::TARGET_ASSET, 'origin' => 3, 'readFromMetadata' => ['IFD0:Model']]);
        $this->define('Lens', 'text', 'shortText', $rich, 300, ['families' => $image, 'target' => self::TARGET_ASSET]);
        $this->define('ISO', 'number', 'iso', $rich, 500, ['facet' => true, 'families' => $image, 'target' => self::TARGET_ASSET, 'origin' => 3, 'readFromMetadata' => ['ExifIFD:ISO']]);
        $this->define('Event', 'text', 'shortText', $rich, 400, ['suggest' => true, 'fallback' => ['en' => '{{ file.filename }}', 'fr' => '{{ file.filename }}'], 'initialValues' => ['_' => '{{ file.metadata(\'XMP-iptcExt:Event\').value }}']]);
        $this->define('Expiry date', 'date', 'date', $rich, 150, ['sortable' => true]);
        $this->define('Review status', 'keyword', 'pool', $rich, 400, ['facet' => true, 'pool' => ['draft', 'in review', 'approved', 'rejected'], 'labels' => ['workflow' => 'review'], 'translations' => ['name' => ['fr' => 'État de relecture']]]);
        $this->define('Region', 'text', 'shortText', $rich, 200, ['translatable' => true, 'suggest' => true]);
        $this->define('Altitude', 'number', 'altitude', $rich, 100, ['sortable' => true, 'target' => self::TARGET_ASSET]);
        $this->define('Release', 'date_time', 'dateTime', $rich, 100, ['sortable' => true]);
        $this->define('Alt text', 'text', 'shortText', $rich, 300, ['translatable' => true, 'origin' => 0, 'aiPrompt' => 'Describe the picture in one sentence', 'families' => $image]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function define(string $name, string $type, string $kind, int $tier, int $fill, array $options = []): void
    {
        $this->definitions[] = [
            'id' => $this->ids->nextOf(Ids::ATTRIBUTE_DEFINITION),
            'name' => $name,
            'slug' => $options['slug'] ?? strtolower(preg_replace('/[^A-Za-z0-9]/', '', $name)),
            'type' => $type,
            'kind' => $kind,
            'tier' => $tier,
            'fill' => $fill,
            'position' => count($this->definitions),
            'multiple' => $options['multiple'] ?? false,
            'max' => $options['max'] ?? 6,
            'translatable' => $options['translatable'] ?? false,
            'facet' => $options['facet'] ?? false,
            'sortable' => $options['sortable'] ?? false,
            'suggest' => $options['suggest'] ?? false,
            'searchable' => $options['searchable'] ?? true,
            'policy' => $options['policy'] ?? 'public',
            'target' => $options['target'] ?? self::TARGET_BOTH,
            'list' => $options['list'] ?? null,
            'families' => $options['families'] ?? self::FAMILY_ANY,
            'enabled' => $options['enabled'] ?? true,
            'editable' => $options['editable'] ?? true,
            'allowInvalid' => $options['allowInvalid'] ?? false,
            'namePriority' => $options['namePriority'] ?? null,
            'fillFromName' => $options['fillFromName'] ?? false,
            'readFromMetadata' => $options['readFromMetadata'] ?? null,
            'writeMetadata' => $options['writeMetadata'] ?? null,
            'writeRenditions' => $options['writeRenditions'] ?? [],
            'initialValues' => $options['initialValues'] ?? null,
            'fallback' => $options['fallback'] ?? null,
            'labels' => $options['labels'] ?? null,
            'translations' => $options['translations'] ?? null,
            'options' => $options['options'] ?? null,
            'aiPrompt' => $options['aiPrompt'] ?? null,
            'searchBoost' => $options['searchBoost'] ?? null,
            'key' => $options['key'] ?? null,
            'origin' => $options['origin'] ?? 1,
            'pool' => $options['pool'] ?? null,
            'annotations' => $options['annotations'] ?? false,
        ];
    }

    private function buildCollections(): void
    {
        $vocabulary = Vocabulary::get();
        $assets = $this->config->assets;
        $count = max(40, min(20000, intdiv($assets, 1500)));
        $userCount = count($this->userIds);

        $nodes = [];
        foreach (self::ROOT_COLLECTIONS as $i => $name) {
            $nodes[] = ['parent' => null, 'depth' => 0, 'name' => $name, 'privacy' => $i % 6, 'owner' => $this->user($i), 'deleted' => self::TRASHED_ROOT === $i];
        }
        for ($i = count($nodes); $i < $count; ++$i) {
            $parent = mt_rand(0, $i - 1);
            for ($try = 0; $nodes[$parent]['depth'] >= 5 && $try < 5; ++$try) {
                $parent = mt_rand(0, $i - 1);
            }
            if ($nodes[$parent]['depth'] >= 5) {
                $parent = $i % count(self::ROOT_COLLECTIONS);
            }
            $nodes[] = [
                'parent' => $parent,
                'depth' => $nodes[$parent]['depth'] + 1,
                'name' => ucfirst($vocabulary->words('en', mt_rand(1, 3))).' '.$i,
                'privacy' => mt_rand(0, 9) < 6 ? $nodes[$parent]['privacy'] : [0, 0, 1, 1, 2, 2, 3, 4, 5][mt_rand(0, 8)],
                'owner' => mt_rand(0, 9) < 7 ? $nodes[$parent]['owner'] : $this->userIds[mt_rand(0, $userCount - 1)],
                'deleted' => $nodes[$parent]['deleted'],
            ];
        }

        // A few big collections, a long tail of small ones
        $weights = [];
        $total = 0.0;
        foreach ($nodes as $i => $node) {
            $weights[$i] = 1 / (1 + mt_rand(0, $count - 1)) ** 0.8;
            $total += $weights[$i];
        }

        $cumulated = 0.0;
        $start = 0;
        foreach ($nodes as $i => $node) {
            $cumulated += $weights[$i];
            $end = $i === $count - 1 ? $assets : (int) ($assets * $cumulated / $total);
            $name = $node['name'];
            $this->collections[] = [
                'id' => $this->ids->nextOf(Ids::COLLECTION),
                'parent' => $node['parent'],
                'depth' => $node['depth'],
                'name' => $name,
                'privacy' => $node['privacy'],
                'owner' => $node['owner'],
                'deleted' => $node['deleted'],
                'start' => $start,
                'end' => $end,
                'key' => 0 === $i % 3 ? 'perf-collection-'.$i : null,
                'translations' => 0 === $i % 4 ? ['name' => ['fr' => $name.' (fr)', 'de' => $name.' (de)']] : null,
            ];
            $start = $end;
        }
    }
}
