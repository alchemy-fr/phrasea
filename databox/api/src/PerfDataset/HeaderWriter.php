<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Writes the first file of a dump: every row that references no asset.
 *
 * Nothing written here is left for a scheduled job to act on: automations are either
 * disabled or without schedule, webhooks are inactive, the trash retention delay outlasts the
 * dates of the dataset and the last version of the terms of use is the empty one, which asks
 * nobody for a signature.
 */
final class HeaderWriter
{
    public const int SAVED_SEARCHES = 12;
    public const int AUTOMATIONS = 6;
    public const int WEBHOOKS = 4;
    public const int TEMPLATES = 5;

    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><circle cx="32" cy="32" r="30" fill="%s"/><text x="32" y="40" font-size="22" text-anchor="middle" fill="#fff">%s</text></svg>';

    private const array TOPICS = ['asset_import:failed', 'automation:report', 'discussion:new_comment'];

    private CopyWriter $writer;
    private Ids $ids;
    private string $workspaceId;
    private int $t0;
    private int $now;

    /** @var array<string, array{userType: int, userId: ?string, objectType: string, objectId: ?string, mask: int}> */
    private array $aces = [];

    /** @var array<string, string> slug => definition id */
    private array $definitionIds = [];

    /**
     * @param \Closure(string): string $encryptSecret seals a workspace secret
     */
    public function __construct(
        private readonly Skeleton $skeleton,
        private readonly \Closure $encryptSecret,
    ) {
    }

    /**
     * @return array<string, int> rows written, by table
     */
    public function write(string $directory): array
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        mt_srand(($config->seed * 31 + 7) & 0x7FFFFFFF);

        $this->writer = new CopyWriter($directory.'/'.$config->headerFile(), $config->gzipLevel);
        $this->ids = $skeleton->ids;
        $this->workspaceId = $skeleton->workspaceId;
        $this->t0 = $config->startAt();
        $this->now = $config->endAt;
        foreach ($skeleton->definitions as $definition) {
            $this->definitionIds[$definition['slug']] = $definition['id'];
        }

        $this->writer->comment(sprintf('Phrasea Databox performance dataset: %d assets, seed %d, preset %s', $config->assets, $config->seed, $config->preset));

        $this->writeWorkspace();
        $this->writePoliciesAndRenditions();
        $this->writeEntityLists();
        $this->writeDefinitions();
        $this->writeCollections();
        $this->writeIntegrations();
        $this->writeRules();
        $this->writeTerms();
        $this->writeTemplates();
        $this->writePagesAndProfiles();
        $this->writeSearches();
        $this->writeNotifierAndWebhooks();
        $this->writePermissions();

        return $this->writer->close();
    }

    private function ts(int $offsetDays = 0): string
    {
        return Rows::ts(min($this->now, $this->t0 + $offsetDays * 86400));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function staticFile(string $mime, string $extension, int $size, string $name, array $extra = []): string
    {
        $id = $this->ids->nextOf(Ids::STATIC_FILE);
        $this->writer->row('file', Rows::file($id, $this->workspaceId, $mime, $extension, $size, $this->t0, $name, $extra));

        return $id;
    }

    private function imageSet(?string $svg, ?string $imageFileId = null, ?string $thumbnailFileId = null): string
    {
        $id = $this->ids->next('image_set');
        $this->writer->row('image_set', [
            'id' => $id,
            'svg_data' => $svg,
            'created_at' => $this->ts(),
            'image_file_id' => $imageFileId,
            'thumbnail_file_id' => $thumbnailFileId,
            'workspace_id' => $this->workspaceId,
        ]);

        return $id;
    }

    private function grant(int $userType, ?string $userId, string $objectType, ?string $objectId, int $mask): void
    {
        $key = $userType.'|'.$userId.'|'.$objectType.'|'.$objectId;
        if (isset($this->aces[$key])) {
            $this->aces[$key]['mask'] |= $mask;

            return;
        }
        $this->aces[$key] = ['userType' => $userType, 'userId' => $userId, 'objectType' => $objectType, 'objectId' => $objectId, 'mask' => $mask];
    }

    private function group(string $role): string
    {
        return $this->skeleton->groupByRole[$role];
    }

    private function writeWorkspace(): void
    {
        $config = $this->skeleton->config;
        $this->writer->row('workspace', [
            'id' => $this->workspaceId,
            'name' => sprintf('Performance dataset (%s assets)', number_format($config->assets, 0, '.', ' ')),
            'owner_id' => $this->skeleton->ownerId,
            'created_at' => $this->ts(),
            'updated_at' => $this->ts(),
            // The delay outlasts the oldest deleted_at of the dataset: emptying the trash removes nothing
            'config' => ['trashRetentionDelay' => 3650, 'attachTermsToExports' => true],
            'enabled_locales' => Vocabulary::LOCALES,
            'slug' => 'perf-'.$config->seed,
            'locale_fallbacks' => ['en'],
            'public' => false,
            'translations' => ['name' => ['fr' => 'Jeu de données de performance', 'de' => 'Leistungsdatensatz']],
        ]);

        $logo = $this->imageSet(
            null,
            $this->staticFile('image/png', 'png', 48_213, 'logo.png', ['alternate_urls' => ['cdn' => 'https://cdn.example.org/perf/logo.png']]),
            $this->staticFile('image/webp', 'webp', 3_870, 'logo-thumbnail.webp'),
        );
        $this->writer->statement(sprintf('UPDATE "workspace" SET "logo_id" = \'%s\' WHERE "id" = \'%s\'', $logo, $this->workspaceId));

        foreach ([['cdn', 'CDN'], ['archive', 'Cold archive']] as [$type, $label]) {
            $this->writer->row('alternate_url', ['id' => $this->ids->next('alternate_url'), 'workspace_id' => $this->workspaceId, 'type' => $type, 'label' => $label, 'created_at' => $this->ts()]);
        }

        foreach (['PERF_DATASET_SEED' => (string) $config->seed, 'CDN_BASE_URL' => 'https://cdn.example.org/perf', 'FEATURE_FLAGS' => 'watermark,blurhash'] as $name => $value) {
            $this->writer->row('workspace_env', ['id' => $this->ids->next('workspace_env'), 'workspace_id' => $this->workspaceId, 'name' => $name, 'value' => $value, 'created_at' => $this->ts(), 'updated_at' => $this->ts()]);
        }
        foreach (['WEBHOOK_SIGNING_KEY', 'PARTNER_API_TOKEN'] as $name) {
            $this->writer->row('workspace_secret', ['id' => $this->ids->next('workspace_secret'), 'workspace_id' => $this->workspaceId, 'name' => $name, 'value' => ($this->encryptSecret)('perf-dataset-'.strtolower($name)), 'created_at' => $this->ts(), 'updated_at' => $this->ts(1)]);
        }
    }

    private function writePoliciesAndRenditions(): void
    {
        $skeleton = $this->skeleton;
        foreach ($skeleton->renditionPolicies as $key => $policy) {
            $this->writer->row('rendition_policy', [
                'id' => $policy['id'],
                'workspace_id' => $this->workspaceId,
                'name' => $policy['name'],
                'created_at' => $this->ts(),
                'public' => $policy['public'],
                'labels' => 'public' === $key ? null : ['perf' => $key],
                'editable' => $policy['editable'],
            ]);
        }
        foreach ($skeleton->attributePolicies as $key => $policy) {
            $this->writer->row('attribute_policy', [
                'id' => $policy['id'],
                'workspace_id' => $this->workspaceId,
                'name' => $policy['name'],
                'created_at' => $this->ts(),
                'editable' => $policy['editable'],
                'public' => $policy['public'],
                'key' => 'public' === $key ? null : 'perf-'.$key,
                'labels' => 'confidential' === $key ? ['classification' => 'restricted'] : null,
            ]);
        }

        $custom = 2;
        $pickSource = 1;
        $renditions = [
            // key => [name, policy, parent, build mode, target, flags]
            'source' => ['Source', 'originals', null, $pickSource, Skeleton::TARGET_ASSET, ['use_as_source' => true, 'download' => true, 'substitutable' => false]],
            'main' => ['Main', 'public', null, $custom, Skeleton::TARGET_BOTH, ['use_as_main' => true, 'download' => true]],
            'preview' => ['Preview', 'public', 'main', $custom, Skeleton::TARGET_BOTH, ['use_as_preview' => true, 'download' => true]],
            'thumbnail' => ['Thumbnail', 'public', 'preview', $custom, Skeleton::TARGET_BOTH, ['use_as_thumbnail' => true, 'build_first' => true]],
            'animatedThumbnail' => ['AnimatedThumbnail', 'public', 'preview', $custom, Skeleton::TARGET_BOTH, ['use_as_animated_thumbnail' => true]],
            'storyContactSheet' => ['StoryContactSheet', 'public', null, $custom, Skeleton::TARGET_STORY, ['use_as_thumbnail' => true, 'use_as_animated_thumbnail' => true, 'build_first' => true]],
            'print' => ['Print', 'locked', null, 0, Skeleton::TARGET_ASSET, ['download' => true, 'priority' => 5, 'labels' => ['usage' => 'print'], 'translations' => ['name' => ['fr' => 'Impression', 'de' => 'Druck']]]],
            'legacy' => ['Legacy', 'originals', null, 0, Skeleton::TARGET_ASSET, ['enabled' => false, 'priority' => -1]],
        ];
        foreach ($renditions as $key => [$name, $policy, $parent, $buildMode, $target, $flags]) {
            $definitionFile = __DIR__.'/../Service/Workspace/renditions/'.$key.'.yaml';
            $this->writer->row('rendition_definition', $flags + [
                'id' => $skeleton->renditions[$key],
                'workspace_id' => $this->workspaceId,
                'policy_id' => $skeleton->renditionPolicies[$policy]['id'],
                'name' => $name,
                'use_as_preview' => false,
                'use_as_thumbnail' => false,
                'use_as_animated_thumbnail' => false,
                'definition' => $custom === $buildMode ? (string) file_get_contents($definitionFile) : null,
                'created_at' => $this->ts(),
                'updated_at' => $this->ts(),
                'priority' => 0,
                'use_as_main' => false,
                'download' => false,
                'key' => $key,
                'substitutable' => true,
                'parent_id' => null !== $parent ? $skeleton->renditions[$parent] : null,
                'build_mode' => $buildMode,
                'target' => $target,
                'build_first' => false,
                'enabled' => true,
                'use_as_source' => false,
            ]);
        }
    }

    private function writeEntityLists(): void
    {
        foreach ($this->skeleton->entityLists as $key => $list) {
            $this->writer->row('entity_list', [
                'id' => $list['id'],
                'workspace_id' => $this->workspaceId,
                'name' => $list['name'],
                'created_at' => $this->ts(),
                'updated_at' => $this->ts(),
                'options' => [] !== $list['options'] ? $list['options'] : null,
                'owner_id' => $list['owner'],
            ]);

            foreach ($list['entities'] as $i => $entity) {
                $imageId = match ($entity['image']) {
                    'svg' => $this->imageSet(sprintf(self::SVG, ['#1565C0', '#2E7D32', '#AD1457'][$i % 3], strtoupper($entity['value'][0]))),
                    'file' => $this->imageSet(
                        null,
                        $this->staticFile('image/jpeg', 'jpg', mt_rand(40_000, 400_000), 'portrait-'.$i.'.jpg'),
                        0 === $i % 4 ? null : $this->staticFile('image/webp', 'webp', mt_rand(2_000, 9_000), 'portrait-'.$i.'-thumbnail.webp'),
                    ),
                    default => null,
                };
                $this->writer->row('attribute_entity', [
                    'id' => $entity['id'],
                    'workspace_id' => $this->workspaceId,
                    'value' => $entity['value'],
                    'position' => $entity['position'],
                    'translations' => $entity['translations'],
                    'created_at' => $this->ts(),
                    'updated_at' => $this->ts($i % 400),
                    'list_id' => $list['id'],
                    'synonyms' => $entity['synonyms'],
                    'status' => $entity['status'],
                    'creator_id' => $entity['creator'],
                    'data' => $entity['data'],
                    'external_id' => $entity['external_id'],
                    'note' => $entity['note'],
                    'image_id' => $imageId,
                    'parent_id' => null !== $entity['parent'] ? $list['entities'][$entity['parent']]['id'] : null,
                    'hierarchy_depth' => $entity['depth'],
                    'placeholder' => $entity['placeholder'],
                ]);
            }
            if ('brands' === $key) {
                $this->writer->flush();
            }
        }
    }

    private function writeDefinitions(): void
    {
        $skeleton = $this->skeleton;
        foreach ($skeleton->definitions as $definition) {
            $this->writer->row('attribute_definition', [
                'id' => $definition['id'],
                'workspace_id' => $this->workspaceId,
                'name' => $definition['name'],
                'type' => $definition['type'],
                'created_at' => $this->ts(),
                'updated_at' => $this->ts($definition['position']),
                'fallback' => $definition['fallback'],
                'searchable' => $definition['searchable'],
                'multiple' => $definition['multiple'],
                'search_boost' => $definition['searchBoost'],
                'translatable' => $definition['translatable'],
                'allow_invalid' => $definition['allowInvalid'],
                'key' => $definition['key'],
                'facet_enabled' => $definition['facet'],
                'slug' => $definition['slug'],
                'policy_id' => $skeleton->attributePolicies[$definition['policy']]['id'],
                'position' => $definition['position'],
                'sortable' => $definition['sortable'],
                'initial_values' => $definition['initialValues'],
                'labels' => $definition['labels'],
                'suggest' => $definition['suggest'],
                'enabled' => $definition['enabled'],
                'translations' => $definition['translations'],
                'entity_list_id' => null !== $definition['list'] ? $skeleton->entityLists[$definition['list']]['id'] : null,
                'options' => $definition['options'],
                'editable' => $definition['editable'],
                'target' => $definition['target'],
                'name_priority' => $definition['namePriority'],
                'fill_from_name' => $definition['fillFromName'],
                'read_from_metadata' => $definition['readFromMetadata'],
                'write_metadata' => $definition['writeMetadata'],
                'ai_prompt' => $definition['aiPrompt'],
            ]);
            foreach ($definition['writeRenditions'] as $rendition) {
                $this->writer->row('attribute_definition_write_rendition', [
                    'attribute_definition_id' => $definition['id'],
                    'rendition_definition_id' => $skeleton->renditions[$rendition],
                ]);
            }
        }
    }

    private function writeCollections(): void
    {
        $skeleton = $this->skeleton;
        $collections = $skeleton->collections;
        $count = count($collections);
        $roles = Skeleton::GROUP_ROLES;
        $userCount = count($skeleton->userIds);

        foreach ($collections as $i => $collection) {
            $createdAt = $this->ts(intdiv($i * 300, $count));
            $this->writer->row('collection', [
                'id' => $collection['id'],
                'parent_id' => null !== $collection['parent'] ? $collections[$collection['parent']]['id'] : null,
                'workspace_id' => $this->workspaceId,
                'name' => $collection['name'],
                'owner_id' => $collection['owner'],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
                'locale' => 0 === $i % 9 ? 'fr' : 'en',
                'privacy' => $collection['privacy'],
                'key' => $collection['key'],
                'deleted_at' => $collection['deleted'] ? Rows::ts($this->now - 2 * 86400) : null,
                'notification_settings' => [],
                'extra_metadata' => 0 === $i % 11 ? ['source' => 'perf-dataset', 'rank' => $i] : null,
                'translations' => $collection['translations'],
            ]);
            if (0 === ($i + 1) % 2000) {
                $this->writer->flush();
            }

            if (null === $collection['parent']) {
                // Each root branch belongs to a team: its group edits it, the next one reads it
                $this->grant(Rows::GROUP, $this->group($roles[$i % count($roles)]), 'collection', $collection['id'], Rows::VIEW | Rows::CREATE | Rows::EDIT | ((Rows::VIEW | Rows::EDIT) << Rows::CHILD_SHIFT));
                $this->grant(Rows::GROUP, $this->group($roles[($i + 3) % count($roles)]), 'collection', $collection['id'], Rows::VIEW | (Rows::VIEW << Rows::CHILD_SHIFT));
                continue;
            }
            switch ($i % 7) {
                case 1:
                    $this->grant(Rows::GROUP, $this->group($roles[mt_rand(0, count($roles) - 1)]), 'collection', $collection['id'], Rows::VIEW | (Rows::VIEW << Rows::CHILD_SHIFT));
                    break;
                case 3:
                    $this->grant(Rows::USER, $skeleton->userIds[mt_rand(1, $userCount - 1)], 'collection', $collection['id'], Rows::VIEW | Rows::EDIT | Rows::SHARE);
                    break;
                case 5:
                    if (0 === $i % 5) {
                        // Listed to every authenticated user
                        $this->grant(Rows::USER, null, 'collection', $collection['id'], Rows::VIEW);
                    }
                    break;
            }
        }
    }

    private function writeIntegrations(): void
    {
        $skeleton = $this->skeleton;
        $ownerId = $skeleton->ownerId;
        $integrations = [
            // key => [integration, name, config, enabled, public, if, workspace]
            'contentCheck' => ['core.content_check', null, [], true, false, null, true],
            'readMetadata' => ['core.read_metadata', null, [], true, false, null, true],
            'rendition' => ['core.rendition', null, [], true, true, null, true],
            'fileAnalyzer' => ['core.file_analyzer', null, ['analyzers' => [['name' => 'checksum'], ['name' => 'doc_unique_id']], 'actions_on_reject' => ['quarantine']], true, false, null, true],
            'baseRenditions' => ['core.rendition', 'Base Renditions', ['renditions' => [$skeleton->renditions['thumbnail']]], true, true, null, true],
            'webhook' => ['core.webhook', 'Partner webhook', ['url' => 'https://hooks.example.org/perf'], false, false, null, true],
            'watermark' => ['core.watermark', 'Copyright watermark', ['attributeName' => 'copyright', 'applyToRenditions' => ['preview']], true, false, 'asset.getSource() != null', true],
            'blurhash' => ['blurhash', 'Blurhash', ['rendition' => $skeleton->renditions['thumbnail']], true, true, null, true],
            'disabled' => ['core.remote_inbox', 'Supplier inbox', ['source' => ['protocol' => 'sftp', 'sftp' => ['host' => 'sftp.example.org', 'port' => 22, 'username' => 'perf', 'root' => '/outgoing']]], false, false, null, true],
            'global' => ['core.read_metadata', 'Shared metadata reader', [], false, true, null, false],
        ];
        foreach ($integrations as $key => [$integration, $name, $integrationConfig, $enabled, $public, $if, $inWorkspace]) {
            $this->writer->row('workspace_integration', [
                'id' => $skeleton->integrations[$key],
                'workspace_id' => $inWorkspace ? $this->workspaceId : null,
                'name' => $name,
                'integration' => $integration,
                'config' => $integrationConfig,
                'created_at' => $this->ts(),
                'updated_at' => $this->ts(),
                'enabled' => $enabled,
                'if' => $if,
                'last_errors' => null,
                'owner_id' => $ownerId,
                'public' => $public,
            ]);
        }
        foreach ([
            'readMetadata' => ['contentCheck'],
            'fileAnalyzer' => ['contentCheck', 'readMetadata'],
            'baseRenditions' => ['contentCheck'],
            'rendition' => ['contentCheck', 'fileAnalyzer', 'baseRenditions'],
            'watermark' => ['rendition'],
            'blurhash' => ['rendition'],
        ] as $source => $needs) {
            foreach ($needs as $target) {
                $this->writer->row('workspace_integration_workspace_integration', [
                    'workspace_integration_source' => $skeleton->integrations[$source],
                    'workspace_integration_target' => $skeleton->integrations[$target],
                ]);
            }
        }

        foreach ([1, 4, 6] as $n => $userIndex) {
            $this->writer->row('integration_token', [
                'id' => $this->ids->next('integration_token'),
                'integration_id' => $skeleton->integrations['webhook'],
                'user_id' => $skeleton->user($userIndex),
                'token' => ['access_token' => 'perf-'.hash('sha256', 'token'.$n), 'token_type' => 'Bearer', 'expires_in' => 3600],
                // One token out of three is expired
                'expires_at' => Rows::ts($this->now + (0 === $n ? -86400 : 30 * 86400)),
                'created_at' => Rows::ts($this->now - 5 * 86400),
                'has_refresh_token' => false,
            ]);
        }

        $this->grant(Rows::GROUP, $this->group('editors'), 'integration', $skeleton->integrations['watermark'], Rows::VIEW | Rows::EDIT);
        $this->grant(Rows::GROUP, $this->group('admins'), 'integration', null, Rows::ALL);
    }

    private function writeRules(): void
    {
        $skeleton = $this->skeleton;
        $keyword = Vocabulary::get()->keywords[3];

        // A rule always has targets: without any it would apply to everyone
        foreach ([
            ['rating >= 3', [[Rows::GROUP, $this->group('external')]]],
            [sprintf('rating >= 2 OR keywords = "%s"', $keyword), [[Rows::GROUP, $this->group('press')], [Rows::USER, $skeleton->user(7)]]],
            ['rating != 1', [[Rows::USER, $skeleton->user(8)]]],
        ] as [$condition, $targets]) {
            $ruleId = $this->ids->next('attribute_filter_rule');
            $this->writer->row('attribute_filter_rule', ['id' => $ruleId, 'workspace_id' => $this->workspaceId, 'condition' => $condition, 'created_at' => $this->ts(30), 'updated_at' => $this->ts(31)]);
            foreach ($targets as [$userType, $userId]) {
                $this->writer->row('attribute_filter_rule_target', ['id' => $this->ids->next('attribute_filter_rule_target'), 'rule_id' => $ruleId, 'user_type' => $userType, 'user_id' => $userId]);
            }
        }

        $collections = $skeleton->collections;
        foreach ([
            ['Hide legal notes from external partners', true, 10, 13, [['hide_attribute', $this->definitionIds['legalnote']]], [[Rows::GROUP, $this->group('external')]]],
            ['Hide originals in the press branch', true, 5, 14, [['hide_rendition', $skeleton->renditions['source']], ['hide_attribute', $this->definitionIds['internalcomment']]], [[Rows::GROUP, $this->group('press')], [Rows::USER, $skeleton->user(9)]]],
            ['Draft policy', false, 0, 15, [['hide_rendition', $skeleton->renditions['print']]], [[Rows::USER, null]]],
        ] as [$name, $enabled, $priority, $collectionIndex, $actions, $users]) {
            $policyId = $this->ids->next('asset_policy');
            $collectionId = $collections[$collectionIndex]['id'];
            $this->writer->row('asset_policy', [
                'id' => $policyId,
                'workspace_id' => $this->workspaceId,
                'name' => $name,
                'enabled' => $enabled,
                'priority' => $priority,
                'conditions' => [['field' => 'collection', 'operator' => '=', 'value' => $collectionId]],
                'actions' => array_map(static fn (array $action): array => ['action' => $action[0], 'definitionId' => $action[1]], $actions),
                'created_at' => $this->ts(60),
                'owner_id' => $skeleton->ownerId,
            ]);
            foreach ($users as [$userType, $userId]) {
                $this->writer->row('asset_policy_user', ['id' => $this->ids->next('asset_policy_user'), 'policy_id' => $policyId, 'user_type' => $userType, 'user_id' => $userId]);
            }
            $this->writer->row('asset_policy_dependency', ['id' => $this->ids->next('asset_policy_dependency'), 'policy_id' => $policyId, 'object_type' => 'collection', 'object_id' => $collectionId]);
        }
    }

    private function writeTerms(): void
    {
        $skeleton = $this->skeleton;
        $vocabulary = Vocabulary::get();
        $pdf = $this->staticFile('application/pdf', 'pdf', 184_320, 'terms-of-use.pdf');

        $versions = [
            [$vocabulary->sentences('en', 120), ['text' => ['fr' => $vocabulary->sentences('fr', 120)]], null, 3],
            [$vocabulary->sentences('en', 200), ['text' => ['fr' => $vocabulary->sentences('fr', 200), 'de' => $vocabulary->sentences('de', 200)]], $pdf, 2],
            // The current version is the empty one: nobody has anything to sign
            ['', null, null, 0],
        ];
        foreach ($versions as $n => [$text, $translations, $fileId, $signedEvery]) {
            $versionId = $this->ids->next('terms_version');
            $this->writer->row('terms_version', [
                'id' => $versionId,
                'workspace_id' => $this->workspaceId,
                'file_id' => $fileId,
                'version' => $n + 1,
                'text' => $text,
                'checksum' => null !== $fileId ? hash('sha256', $fileId) : null,
                'translations' => $translations,
                'created_at' => $this->ts(100 * $n),
            ]);
            foreach ($skeleton->userIds as $i => $userId) {
                if ($signedEvery > 0 && 0 === $i % $signedEvery) {
                    $this->writer->row('terms_signature', ['id' => $this->ids->next('terms_signature'), 'terms_version_id' => $versionId, 'user_id' => $userId, 'created_at' => $this->ts(100 * $n + 1 + $i)]);
                }
            }
        }
    }

    private function writeTemplates(): void
    {
        $skeleton = $this->skeleton;
        $vocabulary = Vocabulary::get();

        for ($i = 0; $i < self::TEMPLATES; ++$i) {
            $templateId = $this->ids->next('asset_data_template');
            $this->writer->row('asset_data_template', [
                'id' => $templateId,
                'collection_id' => 0 === $i % 2 ? $skeleton->collections[$i]['id'] : null,
                'workspace_id' => $this->workspaceId,
                'name' => ['Press release', 'Product shot', 'Event coverage', 'Archive intake', 'Private draft'][$i],
                'public' => $i < 3,
                'owner_id' => $skeleton->user($i),
                'asset_name' => 1 === $i ? 'Product {{ "now"|date("Y") }}' : null,
                'data' => [],
                'created_at' => $this->ts(40 + $i),
                'updated_at' => $this->ts(45 + $i),
                'privacy' => [null, 0, 2, 4, 1][$i],
                'include_collection_children' => 0 === $i,
            ]);
            $this->grant(Rows::GROUP, $this->group('contributors'), 'data_template', $templateId, Rows::VIEW);

            $values = [
                [$this->definitionIds['category'], null, [$skeleton->entityIds['categories'][$i]]],
                [$this->definitionIds['keywords'], null, [$vocabulary->keywords[10 + $i], $vocabulary->keywords[40 + $i]]],
                [$this->definitionIds['description'], 'en', [$vocabulary->sentences('en', 30)]],
                [$this->definitionIds['description'], 'fr', [$vocabulary->sentences('fr', 30)]],
            ];
            foreach (array_slice($values, 0, 2 + $i % 3) as [$definitionId, $locale, $items]) {
                foreach ($items as $position => $value) {
                    $this->writer->row('template_attribute', [
                        'id' => $this->ids->next('template_attribute'),
                        'template_id' => $templateId,
                        'definition_id' => $definitionId,
                        'locale' => $locale,
                        'position' => $position,
                        'value' => $value,
                        'updated_at' => $this->ts(45 + $i),
                        'created_at' => $this->ts(40 + $i),
                        'invalid' => false,
                    ]);
                }
            }
        }

        foreach (['Photo agency', 'Corporate media library'] as $i => $name) {
            $this->writer->row('workspace_template', ['id' => $this->ids->next('workspace_template'), 'name' => $name, 'data' => [], 'created_at' => $this->ts($i), 'updated_at' => $this->ts($i)]);
        }
    }

    private function writePagesAndProfiles(): void
    {
        $skeleton = $this->skeleton;
        $vocabulary = Vocabulary::get();

        foreach ([['welcome', 'Welcome', true, true], ['guidelines', 'Editorial guidelines', false, true], ['press-kit', 'Press kit', true, true], ['draft-page', 'Draft page', false, false]] as $i => [$slug, $title, $public, $enabled]) {
            $pageId = $this->ids->next('page');
            $blocks = [];
            for ($b = 0; $b <= $i; ++$b) {
                $blocks[] = ['type' => 'text', 'text' => $vocabulary->sentences('en', 40)];
            }
            $this->writer->row('page', [
                'id' => $pageId,
                'slug' => $slug,
                'title' => $title,
                'public' => $public,
                'enabled' => $enabled,
                'data' => ['blocks' => $blocks],
                'options' => [],
                'owner_id' => $skeleton->user($i),
                'created_at' => $this->ts(20 + $i),
                'updated_at' => $this->ts(25 + $i),
            ]);
            if (!$public) {
                $this->grant(Rows::GROUP, $this->group('editors'), 'page', $pageId, Rows::VIEW | Rows::EDIT);
            }
        }

        $definition = fn (string $slug): array => [0, $this->definitionIds[$slug], null];
        $builtIn = static fn (string $key): array => [1, null, $key];
        $profiles = [
            ['Editorial', 'Everything an editor needs', true, 0, [], [
                0 => [$definition('name'), $definition('headline'), [2, null, 'Content'], $definition('description'), $definition('keywords'), $definition('category'), [3, null, null], $builtIn('@createdAt'), $builtIn('@owner')],
                1 => [$definition('category'), $definition('keywords'), $definition('country'), $builtIn('@collection'), $builtIn('@privacy'), $builtIn('@type')],
                2 => [$definition('name'), $definition('rating'), $builtIn('@size')],
                3 => [$definition('validated'), $definition('rating')],
            ]],
            ['Technical', null, true, 1, null, [
                0 => [$definition('name'), $definition('width'), $definition('height'), $definition('duration'), $definition('fileweight'), $builtIn('@filename'), $builtIn('@size')],
                1 => [$definition('camera'), $definition('orientation'), $builtIn('@type')],
            ]],
            ['My profile', null, false, 2, false, [
                0 => [$definition('name'), $definition('tags')],
                2 => [$definition('name')],
            ]],
        ];
        foreach ($profiles as $p => [$name, $description, $public, $ownerIndex, $data, $sections]) {
            $dataId = null;
            if (false !== $data) {
                $dataId = $this->ids->next('profile_data');
                $this->writer->row('profile_data', ['id' => $dataId, 'data' => $data]);
            }
            $profileId = $this->ids->next('profile');
            $this->writer->row('profile', [
                'id' => $profileId,
                'name' => $name,
                'description' => $description,
                'public' => $public,
                'owner_id' => $skeleton->user($ownerIndex),
                'created_at' => $this->ts(10 + $p),
                'updated_at' => $this->ts(12 + $p),
                'data_id' => $dataId,
                'default_profile' => false,
            ]);
            if ($public) {
                $this->grant(Rows::GROUP, $this->group('readers'), 'profile', $profileId, Rows::VIEW);
            }

            foreach ($sections as $section => $items) {
                foreach ($items as $position => [$type, $definitionId, $key]) {
                    $options = [];
                    if (2 === $section) {
                        // An item of the grid needs a placement on the card
                        $options['placement'] = 0 === $position ? ['region' => 'below', 'anchor' => 'l'] : ['region' => 'over', 'anchor' => ['bl', 'bc', 'ml'][$position % 3], 'order' => $position];
                    } elseif (3 === $section && 0 === $position) {
                        $options['widget'] = 'radio';
                    }
                    $this->writer->row('profile_item', [
                        'id' => $this->ids->next('profile_item'),
                        'profile_id' => $profileId,
                        'definition_id' => $definitionId,
                        'type' => $type,
                        'key' => $key,
                        'options' => $options,
                        'position' => $position,
                        'section' => $section,
                    ]);
                }
            }
        }

        foreach ($skeleton->userIds as $i => $userId) {
            if (0 === $i % 2) {
                $this->writer->row('user_preference', [
                    'id' => $this->ids->next('user_preference'),
                    'user_id' => $userId,
                    'data' => [[], ['theme' => 'dark'], ['theme' => 'light']][intdiv($i, 2) % 3],
                    'created_at' => $this->ts($i),
                    'updated_at' => $this->ts($i + 3),
                ]);
            }
        }
    }

    private function writeSearches(): void
    {
        $skeleton = $this->skeleton;
        $vocabulary = Vocabulary::get();
        $collection = $skeleton->collections[2]['id'];
        $category = $skeleton->entityIds['categories'][0];

        $searches = [
            ['', []],
            [$vocabulary->keywords[5], []],
            ['', ['rating >= 4']],
            [$vocabulary->keywords[12], ['@privacy = 5']],
            ['', [sprintf('category = "%s"', $category), 'rating >= 2']],
            ['', [sprintf('@collection = "%s"', $collection)]],
            [$vocabulary->words('en', 2), ['rating >= 1', 'rating <= 4', 'rating = 3']],
            ['', ['description IS EMPTY']],
        ];

        $savedIds = [];
        for ($i = 0; $i < self::SAVED_SEARCHES; ++$i) {
            [$query, $conditions] = $searches[$i % count($searches)];
            $savedIds[] = $id = $this->ids->next('saved_search');
            $this->writer->row('saved_search', [
                'id' => $id,
                'name' => 0 === $i % 5 ? null : ucfirst($vocabulary->words('en', 2)),
                'data' => Rows::search($query, $conditions, 0 === $i % 4),
                'owner_id' => $skeleton->user($i),
                'created_at' => $this->ts(50 + $i),
                'updated_at' => $this->ts(60 + $i),
                'privacy' => $i % 3,
            ]);
            if (1 === $i % 3) {
                $this->grant(Rows::GROUP, $this->group('editors'), 'saved_search', $id, Rows::VIEW);
            }
        }

        for ($i = 0; $i < 30; ++$i) {
            [$query, $conditions] = $searches[$i % count($searches)];
            $search = Rows::search($query.($i < count($searches) ? '' : ' '.$vocabulary->keywords[$i]), $conditions);
            $this->writer->row('recent_search', [
                'id' => $this->ids->next('recent_search'),
                'data' => $search,
                'hash' => Rows::searchHash($search),
                'used_at' => Rows::ts($this->now - $i * 3600),
                'owner_id' => $skeleton->user($i % 6),
                'created_at' => Rows::ts($this->now - $i * 7200 - 86400),
            ]);
        }

        // Only the automation without schedule is enabled: it runs on demand, never from the scheduler
        $automations = [
            ['Collect the best rated', true, null, 'new', [['type' => 'add_to_collection', 'config' => ['collectionId' => $skeleton->collections[3]['id']]]], 'success'],
            ['Nightly privacy review', false, '0 3 * * *', 'all', [['type' => 'set_privacy', 'config' => ['privacy' => 2]]], 'partial'],
            ['Weekly report', false, '0 8 * * 1', 'new', [['type' => 'email_report', 'config' => []]], 'success'],
            ['Purge rejected', false, '30 2 1 * *', 'all', [['type' => 'trash', 'config' => []]], 'failed'],
            ['Notify partner', false, '*/30 * * * *', 'new', [['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.org/automation']], ['type' => 'add_to_collection', 'config' => ['collectionId' => $skeleton->collections[4]['id']]]], null],
            ['Never run', false, null, 'new', [['type' => 'set_privacy', 'config' => ['privacy' => 0]]], null],
        ];
        foreach ($automations as $i => [$name, $enabled, $schedule, $scope, $actions, $lastStatus]) {
            $this->writer->row('saved_search_automation', [
                'id' => $this->ids->next('saved_search_automation'),
                'name' => $name,
                'enabled' => $enabled,
                'schedule' => $schedule,
                'timezone' => 0 === $i % 2 ? 'UTC' : 'Europe/Paris',
                'scope' => $scope,
                'actions' => $actions,
                'next_run_at' => null,
                'last_run_at' => null !== $lastStatus ? Rows::ts($this->now - ($i + 1) * 86400) : null,
                'last_run_status' => $lastStatus,
                'consecutive_failures' => 'failed' === $lastStatus ? 3 : 0,
                'created_by' => $skeleton->user($i),
                'created_at' => $this->ts(200 + $i),
                'updated_at' => $this->ts(210 + $i),
                'saved_search_id' => $savedIds[2 + $i],
                'max_assets_per_run' => [1000, 500, 5000][$i % 3],
                'workspace_id' => 5 === $i ? null : $this->workspaceId,
            ]);
        }
    }

    private function writeNotifierAndWebhooks(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;

        foreach ($skeleton->userIds as $i => $userId) {
            $username = $config->users[$i]['username'];
            $subscriberId = $this->ids->next('notifier_subscriber');
            $this->writer->row('notifier_subscriber', [
                'id' => $subscriberId,
                'user_id' => $userId,
                'email' => 0 === $i % 13 && $i > 0 ? null : $username.'@phrasea.local',
                'phone_number' => 0 === $i % 6 ? sprintf('+336%08d', 10_000_000 + $i) : null,
                'locale' => ['en', 'fr', 'de', null][$i % 4],
                'display_name' => 0 === $i % 7 ? null : ucfirst(strtr($username, '-', ' ')),
                'created_at' => $this->ts($i),
                'updated_at' => $this->ts($i),
            ]);
            if (0 === $i % 3) {
                foreach (self::TOPICS as $t => $topic) {
                    $this->writer->row('notifier_preference', [
                        'id' => $this->ids->next('notifier_preference'),
                        'subscriber_id' => $subscriberId,
                        'topic' => $topic,
                        'channel' => ['email', 'in_app', 'sms'][($i + $t) % 3],
                        'enabled' => 0 !== ($i + $t) % 4,
                        'updated_at' => $this->ts($i + 5),
                    ]);
                }
            }
        }

        // Inactive: a webhook that is active is called on every change of an entity
        $webhooks = [
            ['https://hooks.example.org/all', 'perf-secret', true, ['_all'], ['timeout' => 30]],
            ['https://hooks.example.org/assets', null, true, ['asset:create', 'asset:update'], []],
            ['https://partner.example.org/dam/collections', 'perf-secret-2', false, ['collection:create', 'collection:delete'], ['timeout' => 5]],
            ['https://hooks.example.org/none', null, true, null, []],
        ];
        foreach ($webhooks as $i => [$url, $secret, $verifySsl, $events, $options]) {
            $this->writer->row('webhook', [
                'id' => $this->ids->next('webhook'),
                'url' => $url,
                'secret' => $secret,
                'verify_ssl' => $verifySsl,
                'active' => false,
                'events' => $events,
                'options' => $options,
                'created_at' => $this->ts(300 + $i),
            ]);
        }

        // Uploads that are over: nothing is left to resume nor to clean
        for ($i = 0; $i < 6; ++$i) {
            $id = $this->ids->next('multipart_upload');
            $done = 0 !== $i % 3;
            $this->writer->row('multipart_upload', [
                'id' => $id,
                'filename' => sprintf('upload-%02d.%s', $i, ['mp4', 'tif', 'zip'][$i % 3]),
                'type' => ['video/mp4', 'image/tiff', 'application/zip'][$i % 3],
                'size' => 50_000_000 * ($i + 1),
                'upload_id' => substr(hash('sha256', $id), 0, 48),
                'path' => 'uploads/'.gmdate('Y/m/d', $this->now - $i * 86400).'/'.$id,
                'complete' => $done,
                'created_at' => Rows::ts($this->now - $i * 86400),
                'chunk_size' => 0 === $i % 2 ? 10_485_760 : null,
                'owner_id' => 5 === $i ? null : $skeleton->user($i),
                'consumed_at' => $done && 4 !== $i ? null : Rows::ts($this->now - $i * 86400 + 600),
            ]);
        }
    }

    private function writePermissions(): void
    {
        $skeleton = $this->skeleton;
        $child = Rows::CHILD_SHIFT;
        $read = Rows::VIEW;
        $write = Rows::VIEW | Rows::CREATE | Rows::EDIT;

        $this->grant(Rows::GROUP, $this->group('admins'), 'workspace', $this->workspaceId, Rows::ALL | (Rows::ALL << $child));
        $this->grant(Rows::GROUP, $this->group('editors'), 'workspace', $this->workspaceId, $write | Rows::DELETE | ($write << $child));
        $this->grant(Rows::GROUP, $this->group('contributors'), 'workspace', $this->workspaceId, $read | Rows::CREATE | ($read << $child));
        foreach (['readers', 'press', 'marketing', 'legal'] as $role) {
            $this->grant(Rows::GROUP, $this->group($role), 'workspace', $this->workspaceId, $read);
        }
        // Users outside every group: one reads the workspace, one edits it, the others see nothing
        $this->grant(Rows::USER, $skeleton->user(3), 'workspace', $this->workspaceId, $read);
        $this->grant(Rows::USER, $skeleton->user(8), 'workspace', $this->workspaceId, $write | Rows::OPERATOR);

        $this->grant(Rows::GROUP, $this->group('admins'), 'collection', null, Rows::ALL | (Rows::ALL << $child));
        $this->grant(Rows::GROUP, $this->group('admins'), 'asset', null, Rows::ALL);
        $this->grant(Rows::GROUP, $this->group('editors'), 'asset', null, $write | Rows::SHARE);

        $attributePolicies = $skeleton->attributePolicies;
        $this->grant(Rows::GROUP, $this->group('editors'), 'attribute_policy', $attributePolicies['internal']['id'], $write);
        $this->grant(Rows::GROUP, $this->group('marketing'), 'attribute_policy', $attributePolicies['internal']['id'], $read);
        $this->grant(Rows::GROUP, $this->group('legal'), 'attribute_policy', $attributePolicies['confidential']['id'], $write);
        $this->grant(Rows::USER, $skeleton->user(5), 'attribute_policy', $attributePolicies['confidential']['id'], $read);
        $this->grant(Rows::GROUP, $this->group('admins'), 'attribute_policy', null, Rows::ALL);
        $this->grant(Rows::GROUP, $this->group('admins'), 'attribute_policy', $attributePolicies['readonly']['id'], $write);

        $renditionPolicies = $skeleton->renditionPolicies;
        $this->grant(Rows::GROUP, $this->group('editors'), 'rendition_policy', $renditionPolicies['originals']['id'], $write);
        $this->grant(Rows::GROUP, $this->group('press'), 'rendition_policy', $renditionPolicies['originals']['id'], $read);
        $this->grant(Rows::USER, null, 'rendition_policy', $renditionPolicies['public']['id'], $read);
        $this->grant(Rows::GROUP, $this->group('admins'), 'rendition_policy', $renditionPolicies['locked']['id'], $write);

        $lists = $skeleton->entityLists;
        $this->grant(Rows::USER, $skeleton->user(2), 'entity_list', $lists['picks']['id'], Rows::ALL);
        $this->grant(Rows::GROUP, $this->group('editors'), 'entity_list', $lists['people']['id'], $write);
        $this->grant(Rows::GROUP, $this->group('readers'), 'entity_list', $lists['categories']['id'], $read);
        $this->grant(Rows::GROUP, $this->group('admins'), 'entity_list', null, Rows::ALL);

        foreach ($this->aces as $ace) {
            $this->writer->row('access_control_entry', Rows::ace($this->ids->next('access_control_entry'), $ace['userType'], $ace['userId'], $ace['objectType'], $ace['objectId'], $ace['mask'], $this->t0));
        }
        $this->writer->flush();

        $rows = CollectionAccessCalculator::compute($skeleton->collections, $this->workspaceId, $skeleton->ownerId, array_values($this->aces));
        foreach ($rows as $n => $row) {
            $this->writer->row('collection_access', [
                'collection_id' => $row['collectionId'],
                'workspace_id' => $this->workspaceId,
                'user_id' => $row['userId'],
                'privacy' => $row['privacy'],
                'path' => $row['path'],
            ]);
            if (0 === ($n + 1) % 5000) {
                $this->writer->flush();
            }
        }
    }
}
