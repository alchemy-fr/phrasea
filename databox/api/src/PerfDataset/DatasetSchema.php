<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * The tables written by the generator and their columns, in the order of the COPY blocks.
 *
 * The tables are listed in an order satisfying the foreign keys: every dump file flushes
 * its blocks in this order. PerfDatasetSchemaTest fails when the Doctrine mapping gains a table or a
 * column that is neither listed here nor excluded.
 */
final class DatasetSchema
{
    /**
     * Tables holding runtime state only: fake rows would mislead the Elasticsearch populate,
     * the failed message queue or the cache.
     */
    public const array EXCLUDED_TABLES = [
        'esindex_state',
        'populate_pass',
        'messenger_messages',
        'cache_items',
        'doctrine_migration_versions',
    ];

    /**
     * Tables growing with the number of assets: their secondary indexes are dropped during a
     * fast import and rebuilt afterwards.
     */
    public const array HOT_TABLES = [
        'file_metadata',
        'file',
        'asset',
        'collection_asset',
        'attribute',
        'asset_rendition',
    ];

    /**
     * Identity columns, left to the database.
     */
    public const array IDENTITY_COLUMNS = [
        'collection_access' => ['id'],
    ];

    public const array COLUMNS = [
        'workspace' => ['id', 'name', 'owner_id', 'created_at', 'updated_at', 'config', 'enabled_locales', 'slug', 'deleted_at', 'locale_fallbacks', 'public', 'translations', 'logo_id'],
        'file_metadata' => ['id', 'metadata', 'created_at', 'updated_at'],
        'file_overridden_metadata' => ['id', 'metadata', 'created_at', 'updated_at'],
        'file_analysis' => ['id', 'status', 'hash', 'message', 'results', 'created_at'],
        'file' => ['id', 'workspace_id', 'type', 'size', 'checksum', 'path', 'created_at', 'updated_at', 'storage', 'alternate_urls', 'path_public', 'original_name', 'extension', 'metadata_id', 'doc_unique_id', 'overridden_metadata_id', 'analysis_id', 'analyzed_at', 'accepted', 'import_pending', 'detected_type', 'content_rejected', 'expected_checksum'],
        'image_set' => ['id', 'svg_data', 'created_at', 'image_file_id', 'thumbnail_file_id', 'workspace_id', 'source_attribute_id'],
        'rendition_policy' => ['id', 'workspace_id', 'name', 'created_at', 'public', 'labels', 'editable'],
        'rendition_definition' => ['id', 'workspace_id', 'policy_id', 'name', 'use_as_preview', 'use_as_thumbnail', 'use_as_animated_thumbnail', 'definition', 'created_at', 'updated_at', 'priority', 'use_as_main', 'download', 'key', 'labels', 'substitutable', 'parent_id', 'build_mode', 'translations', 'target', 'config', 'build_first', 'enabled', 'last_errors', 'use_as_source'],
        'attribute_policy' => ['id', 'workspace_id', 'name', 'created_at', 'editable', 'public', 'key', 'labels'],
        'entity_list' => ['id', 'workspace_id', 'name', 'created_at', 'updated_at', 'options', 'owner_id'],
        'attribute_entity' => ['id', 'workspace_id', 'value', 'position', 'translations', 'created_at', 'updated_at', 'list_id', 'synonyms', 'status', 'creator_id', 'data', 'external_id', 'note', 'image_id', 'parent_id', 'hierarchy_depth', 'placeholder'],
        'entity_list_audit' => ['id', 'generated_at', 'report', 'owner_id', 'list_id'],
        'attribute_definition' => ['id', 'workspace_id', 'name', 'file_type', 'type', 'created_at', 'updated_at', 'fallback', 'searchable', 'multiple', 'search_boost', 'translatable', 'allow_invalid', 'key', 'facet_enabled', 'slug', 'policy_id', 'position', 'sortable', 'initial_values', 'labels', 'suggest', 'enabled', 'last_errors', 'translations', 'entity_list_id', 'options', 'editable', 'target', 'name_priority', 'fill_from_name', 'read_from_metadata', 'write_metadata', 'ai_prompt'],
        'attribute_definition_write_rendition' => ['attribute_definition_id', 'rendition_definition_id'],
        'collection' => ['id', 'parent_id', 'workspace_id', 'name', 'owner_id', 'created_at', 'updated_at', 'locale', 'privacy', 'key', 'deleted_at', 'notification_settings', 'extra_metadata', 'translations', 'story_asset_id'],
        'asset' => ['id', 'story_collection_id', 'reference_collection_id', 'source_id', 'workspace_id', 'owner_id', 'created_at', 'updated_at', 'locale', 'privacy', 'key', 'attributes_edited_at', 'microseconds', 'sequence', 'notification_settings', 'extra_metadata', 'deleted_at', 'tracking_id', 'external_id', 'status', 'roi'],
        'collection_asset' => ['id', 'collection_id', 'asset_id', 'created_at', 'extra_metadata', 'position'],
        'attribute' => ['id', 'asset_id', 'definition_id', 'locale', 'value', 'created_at', 'updated_at', 'origin', 'origin_vendor', 'origin_user_id', 'origin_vendor_context', 'status', 'confidence', 'position', 'locked', 'asset_annotations', 'invalid', 'embedding'],
        'attribute_version' => ['id', 'workspace_id', 'locale', 'removed', 'added', 'patch', 'base_hash', 'result_hash', 'sequence', 'created_at', 'operation_id', 'actor_type', 'user_id', 'user_name', 'client_id', 'asset_id', 'definition_id'],
        'asset_rendition' => ['id', 'definition_id', 'asset_id', 'file_id', 'created_at', 'updated_at', 'projection', 'build_hash', 'module_hashes', 'locked', 'substituted', 'name', 'build_definition', 'build_options'],
        'collection_access' => ['collection_id', 'workspace_id', 'user_id', 'privacy', 'path'],
        'access_control_entry' => ['id', 'user_type', 'user_id', 'object_type', 'object_id', 'mask', 'created_at', 'parent_id', 'metadata'],
        'workspace_integration' => ['id', 'workspace_id', 'name', 'integration', 'config', 'created_at', 'updated_at', 'enabled', 'if', 'last_errors', 'owner_id', 'public'],
        'workspace_integration_workspace_integration' => ['workspace_integration_source', 'workspace_integration_target'],
        'workspace_env' => ['id', 'workspace_id', 'name', 'value', 'created_at', 'updated_at'],
        'workspace_secret' => ['id', 'workspace_id', 'name', 'value', 'created_at', 'updated_at'],
        'integration_token' => ['id', 'integration_id', 'user_id', 'token', 'expires_at', 'created_at', 'has_refresh_token'],
        'integration_data' => ['id', 'integration_id', 'name', 'key_id', 'user_id', 'value', 'created_at', 'updated_at', 'object_type', 'object_id'],
        'attribute_filter_rule' => ['id', 'workspace_id', 'condition', 'created_at', 'updated_at'],
        'attribute_filter_rule_target' => ['id', 'rule_id', 'user_type', 'user_id'],
        'asset_policy' => ['id', 'workspace_id', 'name', 'enabled', 'priority', 'conditions', 'actions', 'created_at', 'owner_id'],
        'asset_policy_user' => ['id', 'policy_id', 'user_type', 'user_id'],
        'asset_policy_dependency' => ['id', 'policy_id', 'object_type', 'object_id'],
        'terms_version' => ['id', 'workspace_id', 'file_id', 'version', 'text', 'checksum', 'translations', 'created_at'],
        'terms_signature' => ['id', 'terms_version_id', 'user_id', 'created_at'],
        'alternate_url' => ['id', 'workspace_id', 'type', 'label', 'created_at'],
        'asset_data_template' => ['id', 'collection_id', 'workspace_id', 'name', 'public', 'owner_id', 'asset_name', 'data', 'created_at', 'updated_at', 'privacy', 'include_collection_children'],
        'template_attribute' => ['id', 'template_id', 'definition_id', 'translation_origin_id', 'locale', 'position', 'translation_id', 'translation_origin_hash', 'value', 'updated_at', 'created_at', 'invalid'],
        'workspace_template' => ['id', 'name', 'data', 'created_at', 'updated_at'],
        'page' => ['id', 'slug', 'title', 'public', 'enabled', 'data', 'options', 'owner_id', 'created_at', 'updated_at'],
        'profile_data' => ['id', 'data'],
        'profile' => ['id', 'name', 'description', 'public', 'owner_id', 'created_at', 'updated_at', 'data_id', 'default_profile'],
        'profile_item' => ['id', 'profile_id', 'definition_id', 'type', 'key', 'options', 'position', 'section'],
        'user_preference' => ['id', 'user_id', 'data', 'created_at', 'updated_at'],
        'saved_search' => ['id', 'name', 'data', 'owner_id', 'created_at', 'updated_at', 'privacy'],
        'recent_search' => ['id', 'data', 'hash', 'used_at', 'owner_id', 'created_at'],
        'saved_search_automation' => ['id', 'name', 'enabled', 'schedule', 'timezone', 'scope', 'actions', 'next_run_at', 'last_run_at', 'last_run_status', 'consecutive_failures', 'created_by', 'created_at', 'updated_at', 'saved_search_id', 'max_assets_per_run', 'workspace_id'],
        'share' => ['id', 'starts_at', 'expires_at', 'token', 'config', 'created_at', 'updated_at', 'owner_id', 'name', 'enabled', 'renditions_restricted', 'password_hash'],
        'share_asset' => ['share_id', 'asset_id'],
        'share_rendition_definition' => ['share_id', 'rendition_definition_id'],
        'share_granted_rendition_definition' => ['share_id', 'rendition_definition_id'],
        'automation_run' => ['id', 'trigger_type', 'dry_run', 'initiator_id', 'status', 'started_at', 'ended_at', 'matched_count', 'new_count', 'processed_count', 'failed_count', 'action_results', 'error', 'created_at', 'automation_id', 'limit_reached'],
        'automation_seen_asset' => ['first_seen_at', 'run_id', 'automation_id', 'asset_id'],
        'automation_share' => ['id', 'automation_id', 'workspace_id', 'share_id'],
        'asset_relationship' => ['id', 'source_id', 'target_id', 'type', 'sticky', 'created_at', 'updated_at', 'source_file_id', 'integration_id'],
        'asset_attachment' => ['id', 'asset_id', 'attachment_id', 'name', 'priority', 'created_at', 'updated_at', 'extra_metadata'],
        'asset_file_version' => ['id', 'asset_id', 'file_id', 'version_name', 'context', 'created_at'],
        'file_duplicate' => ['id', 'file_id', 'duplicate_file_id', 'analyzer', 'created_at'],
        'file_waveform' => ['id', 'file_id', 'duration', 'peaks', 'version', 'created_at'],
        'asset_embedding' => ['id', 'asset_id', 'vector', 'model', 'dims', 'created_at', 'updated_at'],
        'basket' => ['id', 'name', 'owner_id', 'created_at', 'updated_at', 'description', 'archived_at'],
        'basket_asset' => ['id', 'basket_id', 'asset_id', 'owner_id', 'created_at', 'context', 'position', 'asset_annotations'],
        'thread' => ['id', 'key', 'created_at', 'updated_at'],
        'message' => ['id', 'thread_id', 'author_id', 'content', 'created_at', 'updated_at', 'attachments'],
        'message_attachment_file' => ['message_id', 'file_id'],
        'workflow_state' => ['id', 'state', 'started_at', 'ended_at', 'status', 'name', 'asset_id', 'initiator_id', 'number', 'type', 'workspace_id', 'operation_task_id'],
        'job_state' => ['id', 'workflow_id', 'state', 'job_id', 'triggered_at', 'started_at', 'ended_at', 'status', 'number', 'retryable'],
        'audit_log' => ['id', 'date', 'ip', 'meta', 'action', 'object_type', 'object_id', 'user_id', 'impersonator_id', 'data', 'actor_type', 'client_id', 'user_name', 'object_label', 'workspace_id', 'correlation_id'],
        'change_log' => ['id', 'date', 'ip', 'meta', 'action', 'object_type', 'object_id', 'user_id', 'changes'],
        'asset_import' => ['id', 'format', 'privacy', 'source_path', 'original_name', 'status', 'total', 'created', 'skipped', 'failed', 'error', 'ended_at', 'owner_id', 'created_at', 'updated_at', 'workspace_id', 'collection_id', 'integration_id'],
        'asset_import_error' => ['id', 'line', 'entry_key', 'message', 'import_id'],
        'asset_export' => ['id', 'status', 'owner_id', 'user_data', 'path', 'assets', 'renditions', 'created_at', 'updated_at', 'basket_assets', 'ignore_roi', 'file_name_template'],
        'operation_task' => ['id', 'task', 'payload', 'status', 'output', 'started_at', 'ended_at', 'progress', 'item_total', 'estimated', 'remaining', 'created_at', 'owner_id', 'item_cursor'],
        'operation_task_item' => ['id', 'asset_id', 'claimed_at', 'done_at', 'task_id'],
        'remote_inbox_file' => ['id', 'path', 'size', 'last_modified', 'status', 'manifest', 'sidecars', 'attempts', 'error', 'moved_to', 'created_at', 'updated_at', 'integration_id', 'import_id'],
        'notifier_subscriber' => ['id', 'user_id', 'email', 'phone_number', 'locale', 'display_name', 'created_at', 'updated_at'],
        'notifier_preference' => ['id', 'subscriber_id', 'topic', 'channel', 'enabled', 'updated_at'],
        'notifier_subscription' => ['id', 'subscriber_id', 'event', 'object_type', 'object_id', 'created_at'],
        'notifier_notification' => ['id', 'subscriber_id', 'topic', 'payload', 'read_at', 'created_at'],
        'notifier_broadcast' => ['id', 'topic', 'payload', 'channels', 'directory', 'initiator_user_id', 'exclude_user_id', 'delivered_count', 'failed_count', 'started_at', 'completed_at', 'created_at'],
        'notifier_digest' => ['id', 'subscriber_id', 'topic', 'channel', 'events', 'event_count', 'first_event_at', 'last_event_at', 'created_at'],
        'webhook' => ['id', 'url', 'secret', 'verify_ssl', 'active', 'events', 'options', 'created_at'],
        'webhook_log' => ['id', 'event', 'payload', 'response', 'created_at', 'webhook_id'],
        'multipart_upload' => ['id', 'filename', 'type', 'size', 'upload_id', 'path', 'complete', 'created_at', 'chunk_size', 'owner_id', 'consumed_at'],
    ];

    /**
     * Nullable columns the generator leaves NULL on purpose: their value is either an error
     * report, a state the scheduler acts on, or a reference nothing in a generated workspace has.
     * Any other nullable column gets a value in at least one row.
     */
    public const array NULL_COLUMNS = [
        'workspace' => ['deleted_at'],
        'image_set' => ['source_attribute_id'],
        'rendition_definition' => ['config', 'last_errors'],
        'attribute_definition' => ['file_type', 'last_errors'],
        'access_control_entry' => ['parent_id', 'metadata'],
        'workspace_integration' => ['last_errors'],
        'template_attribute' => ['translation_origin_id', 'translation_id', 'translation_origin_hash'],
        'saved_search_automation' => ['next_run_at'],
        'asset_export' => ['basket_assets'],
    ];

    /**
     * Columns closing a cycle of foreign keys: written NULL, then set by a statement of the dump.
     */
    public const array DEFERRED_COLUMNS = [
        'workspace' => ['logo_id'],
        'collection' => ['story_asset_id'],
    ];

    /**
     * @return list<string>
     */
    public static function columns(string $table): array
    {
        return self::COLUMNS[$table] ?? throw new \InvalidArgumentException(sprintf('Unknown table "%s"', $table));
    }

    public static function quotedColumns(string $table): string
    {
        return '"'.implode('","', self::columns($table)).'"';
    }
}
