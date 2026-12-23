<?php

declare(strict_types=1);

namespace App\PerfDataset;

use Alchemy\Workflow\Date\MicroDateTime;
use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\State\Context;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use Alchemy\Workflow\State\WorkflowState;
use App\Attribute\Version\AttributeTextPatcher;
use App\Entity\Core\Attribute;
use App\Model\AuditActorTypeEnum;
use App\OperationTask\Task\AuditEntityListTask;
use App\Service\Asset\Attribute\AttributeEntity\Audit\DuplicateTermDetector;
use App\Service\Asset\Attribute\AttributeEntity\Audit\TermScorer;
use App\Service\Asset\WorkspaceAssetIngester;

/**
 * Writes the last file of a dump: the tables hanging off assets whose size does not follow
 * the number of assets (shares, baskets, discussions, logs, tasks…).
 *
 * Each table gets a capped number of rows, spread over the whole range of assets. The rows
 * of an asset are found by arithmetic on its index, so nothing is read back from the parts.
 */
final class FooterWriter
{
    /**
     * Rank of the attribute rows written here, past the ones a part may use for an asset.
     */
    private const int ATTRIBUTE_ROW = 0xF00;

    private const int EMBEDDING_DIMS = 512;

    private CopyWriter $writer;
    private Ids $ids;
    private string $workspaceId;
    private int $now;
    private int $assets;

    /** @var array<string, string> slug => definition id */
    private array $definitionIds = [];

    /**
     * Start of the last ingestion task of the workspace that ran.
     *
     * @var array{id: string, startedAt: int}|null
     */
    private ?array $ingestTask = null;

    public function __construct(private readonly Skeleton $skeleton)
    {
    }

    /**
     * @return array<string, int> rows written, by table
     */
    public function write(string $directory): array
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        mt_srand(($config->seed * 131 + 71) & 0x7FFFFFFF);

        $this->writer = new CopyWriter($directory.'/'.$config->footerFile(), $config->gzipLevel);
        // Another space than the header: both number their rows from zero
        $this->ids = new Ids($config->seed, 1);
        $this->workspaceId = $skeleton->workspaceId;
        $this->now = $config->endAt;
        $this->assets = $config->assets;
        foreach ($skeleton->definitions as $definition) {
            $this->definitionIds[$definition['slug']] = $definition['id'];
        }

        $this->writePermissionsAndFaces();
        $this->writeFiles();
        $this->writeRelations();
        $this->writeShares();
        $this->writeAutomationRuns();
        $this->writeBaskets();
        $this->writeDiscussions();
        $this->writeTasks();
        $this->writeWorkflows();
        $this->writeLogs();
        $this->writeNotifications();
        $this->writeAttributeVersions();
        $this->writeEntityListAudits();

        $this->writer->statement('ANALYZE');

        return $this->writer->close();
    }

    /**
     * Distinct indexes of assets that are not stories, spread over the whole range.
     *
     * @return list<int>
     */
    private function spread(int $base, int $offset = 0): array
    {
        $count = $this->skeleton->config->cap($base);
        $indexes = [];
        for ($n = 0; $n < $count; ++$n) {
            $index = (intdiv($n * $this->assets, $count) + $offset) % $this->assets;
            if (!$this->skeleton->isStory($index)) {
                $indexes[$index] = $index;
            }
        }

        return array_values($indexes);
    }

    private function after(int $assetIndex, int $maxDays = 60): int
    {
        return min($this->now, $this->skeleton->timeOf($assetIndex) + mt_rand(60, $maxDays * 86400));
    }

    private function recent(int $maxDays = 300): int
    {
        return $this->now - mt_rand(0, $maxDays * 86400);
    }

    private function user(int $index): string
    {
        return $this->skeleton->user($index);
    }

    /**
     * @return list<float>
     */
    private function vector(int $size = self::EMBEDDING_DIMS): array
    {
        $vector = [];
        for ($i = 0; $i < $size; ++$i) {
            $vector[] = (mt_rand(1, 999) * (mt_rand(0, 1) ? 1 : -1)) / 10000;
        }

        return $vector;
    }

    private function file(string $mime, string $extension, int $size, int $time, ?string $name = null): string
    {
        $id = $this->ids->nextOf(Ids::STATIC_FILE);
        $this->writer->row('file', Rows::file($id, $this->workspaceId, $mime, $extension, $size, $time, $name));

        return $id;
    }

    private function writePermissionsAndFaces(): void
    {
        $skeleton = $this->skeleton;
        $groups = $skeleton->groupIds;

        foreach ($this->spread(2000, 3) as $n => $index) {
            $onGroup = 0 === $n % 3;
            $this->writer->row('access_control_entry', Rows::ace(
                $this->ids->next('access_control_entry'),
                $onGroup ? Rows::GROUP : Rows::USER,
                $onGroup ? $groups[$n % count($groups)] : $this->user($n),
                'asset',
                $skeleton->assetId($index),
                [Rows::VIEW, Rows::VIEW | Rows::EDIT, Rows::VIEW | Rows::SHARE, Rows::VIEW | Rows::EDIT | Rows::DELETE][$n % 4],
                $this->after($index),
            ));
        }

        // Faces found on pictures: a person, the box of the face and its embedding
        $people = $skeleton->entityIds['people'];
        foreach ($this->spread(300, 5) as $n => $index) {
            $ts = Rows::ts($this->after($index, 2));
            for ($face = 0; $face <= $n % 3; ++$face) {
                $this->writer->row('attribute', [
                    'id' => $skeleton->ids->id(Ids::ATTRIBUTE, $index, self::ATTRIBUTE_ROW + $face),
                    'asset_id' => $skeleton->assetId($index),
                    'definition_id' => $this->definitionIds['people'],
                    'value' => $people[count($people) - 1 - ($n * 3 + $face) % 40],
                    'created_at' => $ts,
                    'updated_at' => $ts,
                    'origin' => 0,
                    'origin_vendor' => 'core.face_recognition',
                    'origin_vendor_context' => CopyWriter::json(['face' => $face, 'model' => 'buffalo_l']),
                    'status' => 0 === ($n + $face) % 4 ? 1 : 0,
                    'confidence' => mt_rand(55, 99) / 100,
                    'position' => 100 + $face,
                    'locked' => false,
                    'asset_annotations' => [['type' => 'rect', 'x' => mt_rand(5, 60) / 100, 'y' => mt_rand(5, 60) / 100, 'w' => mt_rand(8, 30) / 100, 'h' => mt_rand(8, 30) / 100]],
                    'invalid' => false,
                    'embedding' => ['m' => 'buffalo_l', 'v' => $this->vector()],
                ]);
            }
        }
        $this->writer->flush();

        foreach ($this->spread(300, 11) as $n => $index) {
            $ts = Rows::ts($this->after($index, 2));
            $this->writer->row('asset_embedding', [
                'id' => $this->ids->next('asset_embedding'),
                'asset_id' => $skeleton->assetId($index),
                'vector' => $this->vector(),
                'model' => 0 === $n % 5 ? 'clip-vit-b-16' : 'clip-vit-b-32',
                'dims' => self::EMBEDDING_DIMS,
                'created_at' => $ts,
                'updated_at' => $ts,
            ]);
        }
        $this->writer->flush();
    }

    private function writeFiles(): void
    {
        $skeleton = $this->skeleton;

        foreach ($this->spread(500, 13) as $n => $index) {
            $versions = 1 + $n % 3;
            for ($v = 0; $v < $versions; ++$v) {
                $time = $this->after($index, 30 * ($v + 1));
                $this->writer->row('asset_file_version', [
                    'id' => $this->ids->next('asset_file_version'),
                    'asset_id' => $skeleton->assetId($index),
                    'file_id' => $this->file('image/jpeg', 'jpg', mt_rand(200_000, 20_000_000), $time, sprintf('version-%d.jpg', $v + 1)),
                    'version_name' => 0 === ($n + $v) % 4 ? null : 'v'.($v + 1),
                    'context' => [],
                    'created_at' => Rows::ts($time),
                ]);
            }
        }

        $duplicates = $this->spread(600, 17);
        for ($n = 0; $n + 1 < count($duplicates); $n += 2) {
            $this->writer->row('file_duplicate', [
                'id' => $this->ids->next('file_duplicate'),
                'file_id' => $skeleton->sourceFileId($duplicates[$n + 1]),
                'duplicate_file_id' => $skeleton->sourceFileId($duplicates[$n]),
                'analyzer' => 0 === $n % 6 ? 'doc_unique_id' : 'checksum',
                'created_at' => Rows::ts($this->after($duplicates[$n + 1], 1)),
            ]);
        }

        foreach ($this->spread(100, 19) as $n => $index) {
            $peaks = [];
            for ($p = 0; $p < 2000; ++$p) {
                $peaks[] = mt_rand(0, 1000) / 1000;
            }
            $this->writer->row('file_waveform', [
                'id' => $this->ids->next('file_waveform'),
                'file_id' => $skeleton->sourceFileId($index),
                'duration' => mt_rand(300, 72000) / 10,
                'peaks' => $peaks,
                'version' => 1,
                'created_at' => Rows::ts($this->after($index, 1)),
            ]);
        }

        $integrations = $skeleton->integrations;
        foreach ($this->spread(500, 23) as $n => $index) {
            $ts = Rows::ts($this->after($index, 3));
            [$integration, $name, $objectType, $objectId, $value] = match ($n % 3) {
                0 => ['blurhash', 'blurhash', 'file', $skeleton->sourceFileId($index), 'L'.substr(base64_encode(hash('sha256', 'blurhash'.$index, true)), 0, 27)],
                1 => ['watermark', 'watermark', 'asset', $skeleton->assetId($index), CopyWriter::json(['applied' => true, 'text' => '© '.Vocabulary::AGENCIES[$n % count(Vocabulary::AGENCIES)]])],
                default => ['fileAnalyzer', 'report', 'file', $skeleton->sourceFileId($index), CopyWriter::json(['analyzers' => ['checksum', 'doc_unique_id'], 'accepted' => 0 !== $n % 30])],
            };
            $this->writer->row('integration_data', [
                'id' => $this->ids->next('integration_data'),
                'integration_id' => $integrations[$integration],
                'name' => $name,
                'key_id' => 0 === $n % 7 ? 'k'.$n : null,
                'user_id' => 0 === $n % 5 ? $this->user($n) : null,
                'value' => $value,
                'created_at' => $ts,
                'updated_at' => $ts,
                'object_type' => $objectType,
                'object_id' => $objectId,
            ]);
        }
        $this->writer->flush();
    }

    private function writeRelations(): void
    {
        $skeleton = $this->skeleton;

        $related = $this->spread(2000, 29);
        for ($n = 0; $n + 1 < count($related); $n += 2) {
            [$source, $target] = [$related[$n], $related[$n + 1]];
            $ts = Rows::ts($this->after($target, 10));
            $saveAs = 0 === $n % 6;
            $this->writer->row('asset_relationship', [
                'id' => $this->ids->next('asset_relationship'),
                'source_id' => $skeleton->assetId($source),
                'target_id' => $skeleton->assetId($target),
                'type' => $saveAs ? 'save_as' : 'attachment',
                'sticky' => 0 === $n % 4,
                'created_at' => $ts,
                'updated_at' => $ts,
                'source_file_id' => $saveAs ? $skeleton->sourceFileId($source) : null,
                'integration_id' => $saveAs ? $skeleton->integrations['watermark'] : null,
            ]);
        }

        $attached = $this->spread(1000, 31);
        for ($n = 0; $n + 1 < count($attached); $n += 2) {
            $ts = Rows::ts($this->after($attached[$n + 1], 10));
            $this->writer->row('asset_attachment', [
                'id' => $this->ids->next('asset_attachment'),
                'asset_id' => $skeleton->assetId($attached[$n]),
                'attachment_id' => $skeleton->assetId($attached[$n + 1]),
                'name' => 0 === $n % 3 ? null : ['Model release', 'Contract', 'Caption sheet', 'Invoice'][$n % 4],
                'priority' => $n % 3,
                'created_at' => $ts,
                'updated_at' => $ts,
                'extra_metadata' => 0 === $n % 10 ? ['origin' => 'perf-dataset'] : null,
            ]);
        }
        $this->writer->flush();
    }

    private function writeShares(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $renditions = $skeleton->renditions;
        $selectable = [$renditions['preview'], $renditions['main'], $renditions['thumbnail'], $renditions['source']];
        $shareCount = $config->cap(200);
        $pool = $this->spread(4000, 37);
        $cursor = 0;

        for ($n = 0; $n < $shareCount && $cursor < count($pool); ++$n) {
            $shareId = $this->ids->next('share');
            $createdAt = $this->recent(400);
            $restricted = 0 === $n % 3;
            $this->writer->row('share', [
                'id' => $shareId,
                'starts_at' => 0 === $n % 5 ? Rows::ts($createdAt + 86400) : null,
                // A share out of four is over
                'expires_at' => match ($n % 4) {
                    0 => Rows::ts($createdAt + 3600),
                    1 => Rows::ts($this->now + 30 * 86400),
                    default => null,
                },
                'token' => substr(strtr(base64_encode(hash('sha512', $shareId, true)), '+/=', 'abc'), 0, 64),
                'config' => [],
                'created_at' => Rows::ts($createdAt),
                'updated_at' => Rows::ts($createdAt),
                'owner_id' => $this->user($n),
                'name' => 0 === $n % 6 ? null : ucfirst(Vocabulary::get()->words('en', 3)),
                'enabled' => 0 !== $n % 9,
                'renditions_restricted' => $restricted,
                'password_hash' => 0 === $n % 7 ? '$2y$13$'.substr(strtr(base64_encode(hash('sha512', 'p'.$shareId, true)), '+=', './'), 0, 53) : null,
            ]);
            for ($a = 1 + $n % 8; $a > 0 && $cursor < count($pool); --$a) {
                $this->writer->row('share_asset', ['share_id' => $shareId, 'asset_id' => $skeleton->assetId($pool[$cursor++])]);
            }
            if ($restricted) {
                $selected = array_slice($selectable, 0, 2 + $n % 3);
                foreach ($selected as $s => $renditionId) {
                    $this->writer->row('share_rendition_definition', ['share_id' => $shareId, 'rendition_definition_id' => $renditionId]);
                    // The renditions granted to the visitors are picked among the selected ones
                    if ($s < 1 + $n % 2) {
                        $this->writer->row('share_granted_rendition_definition', ['share_id' => $shareId, 'rendition_definition_id' => $renditionId]);
                    }
                }
            }
            if ($n < 3) {
                $this->writer->row('automation_share', [
                    'id' => $this->ids->next('automation_share'),
                    'automation_id' => Ids::nth($config->seed, 'saved_search_automation', 1 + $n),
                    'workspace_id' => $this->workspaceId,
                    'share_id' => $shareId,
                ]);
            }
        }
        $this->writer->flush();
    }

    private function writeAutomationRuns(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $statuses = ['success', 'success', 'success', 'partial', 'failed', 'skipped', 'cancelled', 'success', 'running', 'pending'];
        $actions = ['add_to_collection', 'set_privacy', 'email_report', 'trash', 'webhook'];
        $runIds = [];

        $runCount = $config->cap(120);
        for ($n = 0; $n < $runCount; ++$n) {
            $automation = $n % (HeaderWriter::AUTOMATIONS - 1);
            $status = $statuses[$n % count($statuses)];
            $startedAt = $this->recent(200);
            $matched = mt_rand(0, 5000);
            $failed = in_array($status, ['partial', 'failed'], true) ? mt_rand(1, 40) : 0;
            $processed = in_array($status, ['success', 'partial'], true) ? max(0, $matched - $failed) : 0;
            $runIds[$automation][] = $runId = $this->ids->next('automation_run');
            $this->writer->row('automation_run', [
                'id' => $runId,
                'trigger_type' => 0 === $n % 4 ? 'manual' : 'schedule',
                'dry_run' => 0 === $n % 11,
                'initiator_id' => 0 === $n % 4 ? $this->user($n) : null,
                'status' => $status,
                'started_at' => 'pending' === $status ? null : Rows::ts($startedAt),
                'ended_at' => in_array($status, ['pending', 'running'], true) ? null : Rows::ts($startedAt + mt_rand(1, 900)),
                'matched_count' => $matched,
                'new_count' => intdiv($matched, 2),
                'processed_count' => $processed,
                'failed_count' => $failed,
                'action_results' => 'pending' === $status ? [] : [[
                    'type' => $actions[$automation],
                    'status' => $status,
                    'processed' => $processed,
                    'failed' => $failed,
                    'skipped' => 'skipped' === $status ? $matched : 0,
                    'errors' => $failed > 0 ? [['assetId' => $skeleton->assetId(($n * 31) % $this->assets), 'message' => 'Asset is locked'], ['message' => 'Timeout while calling the target']] : [],
                ]],
                'error' => 'failed' === $status ? 'The saved search could not be run: unknown field "legacy"' : null,
                'created_at' => Rows::ts($startedAt - 2),
                'automation_id' => Ids::nth($config->seed, 'saved_search_automation', $automation),
                'limit_reached' => 0 === $n % 13,
            ]);
        }

        foreach ($this->spread(2000, 41) as $n => $index) {
            $automation = $n % 2;
            if (!isset($runIds[$automation])) {
                continue;
            }
            $this->writer->row('automation_seen_asset', [
                'first_seen_at' => Rows::ts($this->recent(200)),
                'run_id' => 0 === $n % 9 ? null : $runIds[$automation][$n % count($runIds[$automation])],
                'automation_id' => Ids::nth($config->seed, 'saved_search_automation', $automation),
                'asset_id' => $skeleton->assetId($index),
            ]);
        }
        $this->writer->flush();
    }

    private function writeBaskets(): void
    {
        $skeleton = $this->skeleton;
        $vocabulary = Vocabulary::get();
        $pool = $this->spread(3000, 43);
        $cursor = 0;

        $basketCount = $skeleton->config->cap(60);
        for ($n = 0; $n < $basketCount && $cursor < count($pool); ++$n) {
            $basketId = $this->ids->next('basket');
            $ownerId = $this->user($n);
            $createdAt = $this->recent(500);
            $this->writer->row('basket', [
                'id' => $basketId,
                'name' => 0 === $n % 8 ? null : ucfirst($vocabulary->words('en', mt_rand(1, 3))),
                'owner_id' => $ownerId,
                'created_at' => Rows::ts($createdAt),
                'updated_at' => Rows::ts($createdAt),
                'description' => 0 === $n % 3 ? $vocabulary->sentences('en', 25) : null,
                'archived_at' => 0 === $n % 10 ? Rows::ts(min($this->now, $createdAt + 30 * 86400)) : null,
            ]);
            // An empty basket, small ones, a few big ones
            $size = match (true) {
                5 === $n % 12 => 0,
                0 === $n % 7 => 120,
                default => mt_rand(1, 25),
            };
            for ($position = 0; $position < $size && $cursor < count($pool); ++$position) {
                $index = $pool[$cursor++];
                $this->writer->row('basket_asset', [
                    'id' => $this->ids->next('basket_asset'),
                    'basket_id' => $basketId,
                    'asset_id' => $skeleton->assetId($index),
                    'owner_id' => 0 === $position % 6 ? $this->user($n + 1) : $ownerId,
                    'created_at' => Rows::ts($createdAt + $position),
                    'context' => match ($position % 9) {
                        0 => ['clip' => ['timeRanges' => [['s' => 2.5, 'e' => 14.0]]]],
                        4 => ['clip' => ['crop' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'h' => 0.4]]],
                        default => null,
                    },
                    'position' => $position,
                    'asset_annotations' => 0 === $position % 15 ? [['type' => 'point', 'x' => 0.42, 'y' => 0.31, 'c' => '#C62828']] : null,
                ]);
            }
            if (0 === $n % 2) {
                $this->writer->row('access_control_entry', Rows::ace($this->ids->next('access_control_entry'), 0 === $n % 4 ? Rows::GROUP : Rows::USER, 0 === $n % 4 ? $skeleton->groupIds[$n % count($skeleton->groupIds)] : $this->user($n + 7), 'basket', $basketId, 0 === $n % 6 ? Rows::VIEW | Rows::EDIT : Rows::VIEW, $createdAt));
            }
        }
        $this->writer->flush();
    }

    private function writeDiscussions(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $vocabulary = Vocabulary::get();

        foreach ($this->spread(150, 47) as $n => $index) {
            $threadId = $this->ids->next('thread');
            $createdAt = $this->after($index, 20);
            $key = match ($n % 10) {
                0 => 'collection:'.$skeleton->collections[intdiv($n, 10) % count($skeleton->collections)]['id'],
                1 => 'file:'.$skeleton->sourceFileId($index),
                default => 'asset:'.$skeleton->assetId($index),
            };
            $messages = 1 + ($n * 7) % 9;
            $this->writer->row('thread', ['id' => $threadId, 'key' => $key, 'created_at' => Rows::ts($createdAt), 'updated_at' => Rows::ts(min($this->now, $createdAt + $messages * 3600))]);

            for ($m = 0; $m < $messages; ++$m) {
                $messageId = $this->ids->next('message');
                $author = ($n + $m * 3) % count($config->users);
                $mentioned = ($author + 1) % count($config->users);
                $content = $vocabulary->sentences(['en', 'en', 'fr'][$m % 3], mt_rand(6, 45));
                if (0 === $m % 4) {
                    $content = sprintf('@[%s](%s) %s', $config->users[$mentioned]['username'], $config->users[$mentioned]['id'], $content);
                }
                if (2 === $m % 5) {
                    $content .= "\n\n- **".$vocabulary->words('en', 3)."**\n- _".$vocabulary->words('en', 4).'_';
                }
                $ts = Rows::ts(min($this->now, $createdAt + $m * 3600));
                $attachments = null;
                if (1 === $m % 6) {
                    $fileId = $this->file('image/png', 'png', mt_rand(20_000, 900_000), $createdAt, 'screenshot-'.$m.'.png');
                    $attachments = [['type' => 'file', 'content' => CopyWriter::json(['id' => $fileId])]];
                    $this->writer->row('message_attachment_file', ['message_id' => $messageId, 'file_id' => $fileId]);
                } elseif (3 === $m % 6) {
                    $attachments = [['type' => 'annotation', 'content' => CopyWriter::json(['type' => 'rect', 'x' => 0.2, 'y' => 0.3, 'w' => 0.25, 'h' => 0.2, 'c' => '#1565C0'])]];
                }
                $this->writer->row('message', [
                    'id' => $messageId,
                    'thread_id' => $threadId,
                    'author_id' => $config->users[$author]['id'],
                    'content' => $content,
                    'created_at' => $ts,
                    'updated_at' => 0 === $m % 7 ? Rows::ts(min($this->now, $createdAt + $m * 3600 + 120)) : $ts,
                    'attachments' => $attachments,
                ]);
            }
        }
        $this->writer->flush();
    }

    private function writeWorkflows(): void
    {
        $skeleton = $this->skeleton;
        $integrations = $skeleton->integrations;
        $workflowName = 'asset-ingest:'.$this->workspaceId;
        $jobs = [
            'core.content_check:'.$integrations['contentCheck'],
            'core.read_metadata:'.$integrations['readMetadata'].':extract',
            'core.file_analyzer:'.$integrations['fileAnalyzer'].':analyze',
            'core.rendition:'.$integrations['rendition'].':build:'.$skeleton->renditions['thumbnail'],
            'core.rendition:'.$integrations['rendition'].':build:'.$skeleton->renditions['preview'],
        ];
        $workflowClass = new \ReflectionClass(WorkflowState::class);
        $jobClass = new \ReflectionClass(JobState::class);

        foreach ($this->spread(200, 53) as $n => $index) {
            $assetId = $skeleton->assetId($index);
            $workflowId = $this->ids->next('workflow_state');
            $started = $skeleton->timeOf($index) + 2;
            // Some assets were ingested again by a task run on the whole workspace
            $again = 0 === $n % 8;
            $taskId = null;
            if ($again && null !== $this->ingestTask && $started < $this->ingestTask['startedAt']) {
                $taskId = $this->ingestTask['id'];
                $started = $this->ingestTask['startedAt'] + 5 + $n;
            }
            // Most ingests went through; some failed on a job, were cancelled, or are still running
            $outcome = match ($n % 10) {
                3 => WorkflowState::STATUS_FAILURE,
                6 => WorkflowState::STATUS_CANCELLED,
                9 => WorkflowState::STATUS_STARTED,
                default => WorkflowState::STATUS_SUCCESS,
            };
            $ended = WorkflowState::STATUS_STARTED === $outcome ? null : $started + mt_rand(4, 600);
            $initiatorId = 0 === $n % 3 ? null : $this->user($n);
            $context = null !== $initiatorId ? ['userId' => $initiatorId] : [];
            if (null !== $taskId) {
                $context[WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID] = $taskId;
            }

            /** @var WorkflowState $state */
            $state = $workflowClass->newInstanceWithoutConstructor();
            $state->__unserialize([
                'startedAt' => $this->microTime($started),
                'endedAt' => null !== $ended ? $this->microTime($ended) : null,
                'event' => new WorkflowEvent('asset_ingest', ['assetId' => $assetId, 'workspaceId' => $this->workspaceId, 'importSource' => 0 === $n % 5 ? 'remote_inbox' : null]),
                'workflowName' => $workflowName,
                'id' => $workflowId,
                'status' => $outcome,
                'context' => new Context($context),
            ]);
            $this->writer->row('workflow_state', [
                'id' => $workflowId,
                'state' => serialize($state),
                'started_at' => Rows::ts($started),
                'ended_at' => null !== $ended ? Rows::ts($ended) : null,
                'status' => $outcome,
                'name' => $workflowName,
                'asset_id' => $assetId,
                'initiator_id' => $initiatorId,
                'number' => $again ? 2 : 1,
                'type' => 'asset-ingest',
                'workspace_id' => $this->workspaceId,
                'operation_task_id' => $taskId,
            ]);

            $failingJob = WorkflowState::STATUS_FAILURE === $outcome ? 2 + $n % 3 : null;
            // One failure out of two is transient: the job can be retried
            $transient = 0 === intdiv($n, 10) % 2;
            foreach ($jobs as $j => $jobId) {
                $status = match (true) {
                    null !== $failingJob && $j === $failingJob => JobState::STATUS_FAILURE,
                    null !== $failingJob && $j > $failingJob => JobState::STATUS_SKIPPED,
                    WorkflowState::STATUS_CANCELLED === $outcome && $j >= 3 => JobState::STATUS_CANCELLED,
                    WorkflowState::STATUS_STARTED === $outcome && 3 === $j => JobState::STATUS_RUNNING,
                    WorkflowState::STATUS_STARTED === $outcome && 4 === $j => JobState::STATUS_TRIGGERED,
                    default => JobState::STATUS_SUCCESS,
                };
                $triggered = $started + $j;
                $jobStarted = in_array($status, [JobState::STATUS_TRIGGERED, JobState::STATUS_SKIPPED], true) ? null : $triggered + 1;
                $jobEnded = null === $jobStarted || JobState::STATUS_RUNNING === $status ? null : $jobStarted + mt_rand(1, 90);
                $jobStateId = $this->ids->next('job_state');
                $retryable = JobState::STATUS_FAILURE === $status ? $transient : null;

                /** @var JobState $jobState */
                $jobState = $jobClass->newInstanceWithoutConstructor();
                $jobState->__unserialize([
                    'workflowId' => $workflowId,
                    'jobId' => $jobId,
                    'status' => $status,
                    'outputs' => new Outputs(JobState::STATUS_SUCCESS === $status ? ['done' => true] : []),
                    'inputs' => new Inputs(['assetId' => $assetId]),
                    'triggeredAt' => $this->microTime($triggered),
                    'startedAt' => null !== $jobStarted ? $this->microTime($jobStarted) : null,
                    'endedAt' => null !== $jobEnded ? $this->microTime($jobEnded) : null,
                    'errors' => match ($retryable) {
                        true => ['The storage did not answer in time'],
                        false => ['Rendition build failed: the source file cannot be decoded'],
                        null => [],
                    },
                    'skipReason' => JobState::STATUS_SKIPPED === $status ? 'A needed job failed' : null,
                    'id' => $jobStateId,
                    'number' => 0,
                    'retryable' => $retryable,
                ]);
                $this->writer->row('job_state', [
                    'id' => $jobStateId,
                    'workflow_id' => $workflowId,
                    'state' => serialize($jobState),
                    'job_id' => $jobId,
                    'triggered_at' => Rows::ts($triggered),
                    'started_at' => null !== $jobStarted ? Rows::ts($jobStarted) : null,
                    'ended_at' => null !== $jobEnded ? Rows::ts($jobEnded) : null,
                    'status' => $status,
                    'number' => 0,
                    'retryable' => $retryable,
                ]);
            }
        }
        $this->writer->flush();
    }

    private function microTime(int $time): MicroDateTime
    {
        return new MicroDateTime(gmdate('Y-m-d\TH:i:s\Z', $time), mt_rand(0, 999_999));
    }

    private function writeLogs(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $userCount = count($config->users);

        // Dated within the last months: the purge of the old audit entries leaves them alone
        foreach ($this->spread(5000, 59) as $n => $index) {
            $user = $config->users[$n % $userCount];
            $onCollection = 0 === $n % 9;
            $collection = $skeleton->collections[$n % count($skeleton->collections)];
            $actorType = match ($n % 20) {
                0 => 2,
                1 => 3,
                2 => 4,
                default => 1,
            };
            $this->writer->row('audit_log', [
                'id' => $this->ids->next('audit_log'),
                'date' => Rows::ts($this->recent()),
                'ip' => 0 === $n % 12 ? null : sprintf('%d.%d.%d.%d', 10 + $n % 200, $n % 256, ($n * 7) % 256, 1 + $n % 254),
                'meta' => 0 === $n % 3 ? ['userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'] : [],
                'action' => 1 + $n % 33,
                'object_type' => $onCollection ? 2 : 1,
                'object_id' => $onCollection ? $collection['id'] : $skeleton->assetId($index),
                'user_id' => 1 === $actorType ? $user['id'] : null,
                'impersonator_id' => 0 === $n % 150 ? $skeleton->ownerId : null,
                'data' => 0 === $n % 4 ? ['changes' => ['privacy' => [0, 2]]] : [],
                'actor_type' => $actorType,
                'client_id' => 1 === $actorType ? null : 'databox-indexer',
                'user_name' => 1 === $actorType ? $user['username'] : null,
                'object_label' => $onCollection ? $collection['name'] : 'REF-'.$index,
                'workspace_id' => 0 === $n % 50 ? null : $this->workspaceId,
                'correlation_id' => 0 === $n % 5 ? $this->ids->id(Ids::OTHER, $n, 0xC0) : null,
            ]);
            if (0 === ($n + 1) % 2000) {
                $this->writer->flush();
            }
        }

        foreach ($this->spread(2000, 61) as $n => $index) {
            $action = 1 + $n % 3;
            $this->writer->row('change_log', [
                'id' => $this->ids->next('change_log'),
                'date' => Rows::ts($this->recent()),
                'ip' => 0 === $n % 10 ? null : sprintf('192.168.%d.%d', $n % 256, 1 + $n % 254),
                'meta' => [],
                'action' => $action,
                'object_type' => 1,
                'object_id' => $skeleton->assetId($index),
                'user_id' => 0 === $n % 15 ? null : $this->user($n),
                'changes' => 3 === $action ? [] : ['privacy' => [mt_rand(0, 2), mt_rand(3, 5)], 'ownerId' => [$this->user($n), $this->user($n + 1)]],
            ]);
        }
        $this->writer->flush();
    }

    private function writeTasks(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $collections = $skeleton->collections;

        $importIds = [];
        $importCount = $config->cap(12);
        for ($n = 0; $n < $importCount; ++$n) {
            $importIds[] = $importId = $this->ids->next('asset_import');
            $status = $n % 5;
            $createdAt = $this->recent(200);
            $total = mt_rand(10, 50000);
            $failed = 3 === $status ? mt_rand(1, 20) : ($n % 2 ? mt_rand(0, 3) : 0);
            $this->writer->row('asset_import', [
                'id' => $importId,
                'format' => 0 === $n % 3 ? 'ndjson' : 'json',
                'privacy' => [null, 0, 2, 5][$n % 4],
                'source_path' => 'imports/'.gmdate('Y/m/d', $createdAt).'/'.$importId.(0 === $n % 3 ? '.ndjson' : '.json'),
                'original_name' => 0 === $n % 4 ? null : sprintf('batch-%03d.json', $n),
                'status' => $status,
                'total' => 0 === $status ? null : $total,
                'created' => $status >= 2 ? $total - $failed - 5 : 0,
                'skipped' => $status >= 2 ? 5 : 0,
                'failed' => $failed,
                'error' => 4 === $status ? 'The file is not a valid JSON document' : null,
                'ended_at' => $status >= 2 ? Rows::ts($createdAt + mt_rand(10, 4000)) : null,
                'owner_id' => $this->user($n),
                'created_at' => Rows::ts($createdAt),
                'updated_at' => Rows::ts($createdAt + 5),
                'workspace_id' => $this->workspaceId,
                'collection_id' => 0 === $n % 2 ? $collections[$n % count($collections)]['id'] : null,
                'integration_id' => 0 === $n % 6 ? $skeleton->integrations['disabled'] : null,
            ]);
            for ($e = 0; $e < $failed; ++$e) {
                $this->writer->row('asset_import_error', [
                    'id' => $this->ids->next('asset_import_error'),
                    'line' => 1 + $e * 17,
                    'entry_key' => 0 === $e % 3 ? null : 'entry-'.($e * 17),
                    'message' => ['Unknown attribute "caption"', 'The source file is not reachable', 'Invalid date "31/02/2024"', 'Collection not found'][$e % 4],
                    'import_id' => $importId,
                ]);
            }
        }

        $exported = $this->spread(1200, 67);
        $exportCount = $config->cap(40);
        for ($n = 0; $n < $exportCount; ++$n) {
            $exportId = $this->ids->next('asset_export');
            $status = $n % 4;
            $createdAt = $this->recent(100);
            $user = $config->users[$n % count($config->users)];
            $assetIds = [];
            for ($a = 0; $a < 1 + $n % 25; ++$a) {
                $assetIds[] = $skeleton->assetId($exported[($n * 25 + $a) % count($exported)]);
            }
            $this->writer->row('asset_export', [
                'id' => $exportId,
                'status' => $status,
                'owner_id' => $user['id'],
                'user_data' => ['id' => $user['id'], 'groupsId' => array_map(static fn (int $g): string => $config->groups[$g]['id'], DatasetConfig::groupIndexesOfUser($n % count($config->users), count($config->groups))), 'roles' => [], 'scopes' => []],
                'path' => 2 === $status ? 'exports/'.gmdate('Y/m/d', $createdAt).'/'.$exportId.'.zip' : null,
                'assets' => array_values(array_unique($assetIds)),
                'renditions' => 0 === $n % 2 ? [$skeleton->renditions['main']] : [$skeleton->renditions['preview'], $skeleton->renditions['source']],
                'created_at' => Rows::ts($createdAt),
                'updated_at' => Rows::ts($createdAt + 30),
                'basket_assets' => null,
                'ignore_roi' => 0 === $n % 5,
                'file_name_template' => 0 === $n % 6 ? '{{ asset.id }}' : null,
            ]);
        }

        $tasks = ['index_assets', 'recompute_initial_values', 'store_fallback_attributes', 'import_entities', 'switch_attribute_locales', 'ingest_workspace_assets', 'import_files'];
        $items = $this->spread(3000, 71);
        $cursor = 0;
        $taskCount = $config->cap(20);
        for ($n = 0; $n < $taskCount; ++$n) {
            $taskId = $this->ids->next('operation_task');
            $task = $tasks[$n % count($tasks)];
            $status = $n % 5;
            $createdAt = $this->recent(120);
            if ('ingest_workspace_assets' === $task && $status > 0) {
                $this->ingestTask = ['id' => $taskId, 'startedAt' => $createdAt + 3];
            }
            $total = mt_rand(100, 500000);
            $progress = match ($status) {
                0 => 0,
                2 => $total,
                default => intdiv($total, 3),
            };
            $this->writer->row('operation_task', [
                'id' => $taskId,
                'task' => $task,
                'payload' => match ($task) {
                    'import_entities' => ['listId' => $skeleton->entityLists['brands']['id']],
                    'switch_attribute_locales' => ['workspaceId' => $this->workspaceId, 'from' => 'de', 'to' => 'en'],
                    'recompute_initial_values', 'store_fallback_attributes' => ['workspaceId' => $this->workspaceId, 'definitionId' => $this->definitionIds['event']],
                    default => ['workspaceId' => $this->workspaceId],
                },
                'status' => $status,
                'output' => match ($status) {
                    2 => 'Done',
                    3 => 'Stopped on an error: Elasticsearch did not answer in time',
                    default => null,
                },
                'started_at' => 0 === $status ? null : Rows::ts($createdAt + 3),
                'ended_at' => $status >= 2 ? Rows::ts($createdAt + mt_rand(30, 7000)) : null,
                'progress' => $progress,
                'item_total' => 0 === $status ? null : $total,
                'estimated' => 1 === $status ? '12 mins, 40 secs' : null,
                'remaining' => 1 === $status ? '8 mins, 5 secs' : null,
                'created_at' => Rows::ts($createdAt),
                'owner_id' => $this->user($n),
                'item_cursor' => 1 === $status && [] !== $items ? $skeleton->assetId($items[0]) : null,
            ]);
            // Items are only tracked by the tasks walking the assets
            if (in_array($task, ['index_assets', 'ingest_workspace_assets'], true) && $status > 0) {
                for ($i = 0; $i < 150 && $cursor < count($items); ++$i) {
                    $claimed = $createdAt + 5 + $i;
                    $this->writer->row('operation_task_item', [
                        'id' => $this->ids->next('operation_task_item'),
                        'asset_id' => $skeleton->assetId($items[$cursor++]),
                        'claimed_at' => Rows::ts($claimed),
                        'done_at' => 2 === $status || 0 !== $i % 4 ? Rows::ts($claimed + 1) : null,
                        'task_id' => $taskId,
                    ]);
                }
            }
        }

        $inboxCount = $config->cap(60);
        for ($n = 0; $n < $inboxCount; ++$n) {
            // Nothing is left pending: the inbox is disabled, and would not pick anything up
            $status = ['done', 'done', 'done', 'failed', 'done', 'processing'][$n % 6];
            $createdAt = $this->recent(90);
            $name = sprintf('delivery-%04d.%s', $n, 0 === $n % 10 ? 'json' : 'jpg');
            $this->writer->row('remote_inbox_file', [
                'id' => $this->ids->next('remote_inbox_file'),
                'path' => 'incoming/'.gmdate('Y-m-d', $createdAt).'/'.$name,
                'size' => 0 === $n % 15 ? null : mt_rand(10_000, 80_000_000),
                'last_modified' => $createdAt - 600,
                'status' => $status,
                'manifest' => 0 === $n % 10,
                'sidecars' => 0 === $n % 4 ? ['incoming/'.gmdate('Y-m-d', $createdAt).'/'.$name.'.xmp'] : null,
                'attempts' => 'failed' === $status ? 3 : 1,
                'error' => 'failed' === $status ? 'The file changed while it was being downloaded' : null,
                'moved_to' => match ($status) {
                    'done' => 'processed/'.$name,
                    'failed' => 'failed/'.$name,
                    default => null,
                },
                'created_at' => Rows::ts($createdAt),
                'updated_at' => Rows::ts($createdAt + 60),
                'integration_id' => $skeleton->integrations['disabled'],
                'import_id' => 0 === $n % 10 && [] !== $importIds ? $importIds[$n % count($importIds)] : null,
            ]);
        }
        $this->writer->flush();
    }

    private function writeNotifications(): void
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $userCount = count($config->users);
        $topics = ['discussion:new_comment', 'automation:report', 'asset_import:failed'];
        $subscriber = static fn (int $userIndex): string => Ids::nth($config->seed, 'notifier_subscriber', $userIndex % $userCount);

        foreach ($this->spread(200, 73) as $n => $index) {
            // A subscriber follows a collection once
            $onCollection = 0 === $n % 4 && $n < 4 * min($userCount, count($skeleton->collections));
            $this->writer->row('notifier_subscription', [
                'id' => $this->ids->next('notifier_subscription'),
                'subscriber_id' => $subscriber($n),
                'event' => $onCollection ? 'collection:asset_added' : ['asset:update', 'discussion:new_comment', 'asset:delete'][$n % 3],
                'object_type' => $onCollection ? 'collection' : 'asset',
                'object_id' => $onCollection ? $skeleton->collections[intdiv($n, 4)]['id'] : $skeleton->assetId($index),
                'created_at' => Rows::ts($this->after($index, 100)),
            ]);
        }

        foreach ($this->spread(1000, 79) as $n => $index) {
            $topic = $topics[$n % 3];
            $createdAt = $this->recent(120);
            $this->writer->row('notifier_notification', [
                'id' => $this->ids->next('notifier_notification'),
                'subscriber_id' => $subscriber($n * 3),
                'topic' => $topic,
                'payload' => match ($topic) {
                    'discussion:new_comment' => ['assetId' => $skeleton->assetId($index), 'author' => $config->users[$n % $userCount]['username'], 'url' => '/assets/'.$skeleton->assetId($index).'#discussion'],
                    'automation:report' => ['automationId' => Ids::nth($config->seed, 'saved_search_automation', $n % HeaderWriter::AUTOMATIONS), 'processed' => mt_rand(0, 900), 'failed' => $n % 4],
                    default => ['importId' => $this->ids->id(Ids::OTHER, $n, 0xC1), 'error' => 'The file is not a valid JSON document'],
                },
                'read_at' => 0 === $n % 3 ? null : Rows::ts(min($this->now, $createdAt + mt_rand(60, 86400))),
                'created_at' => Rows::ts($createdAt),
            ]);
        }

        $broadcastCount = $config->cap(20);
        for ($n = 0; $n < $broadcastCount; ++$n) {
            $createdAt = $this->recent(120);
            $done = 0 !== $n % 6;
            $this->writer->row('notifier_broadcast', [
                'id' => $this->ids->next('notifier_broadcast'),
                'topic' => $topics[$n % 3],
                'payload' => ['title' => 'Maintenance window', 'message' => Vocabulary::get()->sentences('en', 20)],
                'channels' => [null, ['email'], ['in_app', 'email']][$n % 3],
                'directory' => 0 === $n % 4 ? 'group' : 'all',
                'initiator_user_id' => 0 === $n % 5 ? null : $this->user($n),
                'exclude_user_id' => 0 === $n % 7 ? $this->user($n + 1) : null,
                'delivered_count' => $done ? mt_rand(1, $userCount) : 0,
                'failed_count' => 0 === $n % 9 ? 2 : 0,
                'started_at' => Rows::ts($createdAt + 1),
                // A broadcast without end date would be resumed: all of them are over
                'completed_at' => Rows::ts($createdAt + mt_rand(2, 300)),
                'created_at' => Rows::ts($createdAt),
            ]);
        }

        $digestCount = min($userCount, $config->cap(12));
        for ($n = 0; $n < $digestCount; ++$n) {
            $first = $this->now - mt_rand(600, 3000);
            $events = [];
            for ($e = 0; $e <= $n % 4; ++$e) {
                $events[] = ['assetId' => $skeleton->assetId(($n * 97 + $e) % $this->assets), 'author' => $config->users[($n + $e) % $userCount]['username']];
            }
            $this->writer->row('notifier_digest', [
                'id' => $this->ids->next('notifier_digest'),
                'subscriber_id' => $subscriber($n),
                'topic' => $topics[$n % 2],
                'channel' => 0 === $n % 3 ? 'in_app' : 'email',
                'events' => $events,
                'event_count' => count($events),
                'first_event_at' => Rows::ts($first),
                'last_event_at' => Rows::ts($first + 300),
                'created_at' => Rows::ts($first),
            ]);
        }

        foreach ($this->spread(300, 83) as $n => $index) {
            $webhook = $n % HeaderWriter::WEBHOOKS;
            $this->writer->row('webhook_log', [
                'id' => $this->ids->next('webhook_log'),
                'event' => ['asset:create', 'asset:update', 'collection:create', 'asset:delete'][$n % 4],
                'payload' => ['id' => $skeleton->assetId($index), 'event' => ['create', 'update', 'create', 'delete'][$n % 4], 'workspaceId' => $this->workspaceId],
                'response' => match ($n % 6) {
                    0 => null,
                    1 => 'HTTP 500: upstream error',
                    default => 'HTTP 200: {"ok":true}',
                },
                'created_at' => Rows::ts($this->recent(60)),
                'webhook_id' => Ids::nth($config->seed, 'webhook', $webhook),
            ]);
        }
        $this->writer->flush();
    }

    /**
     * History of the attributes of some assets. The current values are drawn by the parts, which are
     * not read back: each history ends on a value removed, so that it applies to any current state.
     */
    private function writeAttributeVersions(): void
    {
        $vocabulary = Vocabulary::get();
        $patcher = new AttributeTextPatcher();

        foreach ($this->spread(3000, 73) as $n => $index) {
            switch ($n % 3) {
                case 0:
                    // A batch edit removing a keyword from many assets
                    $this->writeAttributeHistory($n, $index, 'keywords', null, [
                        ['removed' => ['to-sort-'.intdiv($n, 150)]],
                    ], $this->ids->id(Ids::OTHER, intdiv($n, 150), 0xC1));
                    break;
                case 1:
                    $region = ucfirst($vocabulary->words('fr', 3));
                    $this->writeAttributeHistory($n, $index, 'region', 'fr', [
                        ['added' => [$region]],
                        ['removed' => [$region]],
                    ]);
                    break;
                default:
                    // A long text corrected, then cleared
                    $start = $vocabulary->sentences('en', 70);
                    $end = $vocabulary->sentences('en', 70);
                    $old = $start.' '.$vocabulary->sentences('en', 8).' '.$end;
                    $new = $start.' '.$vocabulary->sentences('en', 8).' '.$end;
                    $patch = $patcher->makeExact($new, $old);
                    $this->writeAttributeHistory($n, $index, 'legalnote', null, [
                        ['added' => [$old]],
                        null !== $patch
                            ? ['removed' => [null], 'patch' => $patch, 'base_hash' => AttributeTextPatcher::hash($new), 'result_hash' => AttributeTextPatcher::hash($old)]
                            : ['removed' => [$old], 'added' => [$new]],
                        ['removed' => [$new]],
                    ]);
            }
            if (0 === ($n + 1) % 1000) {
                $this->writer->flush();
            }
        }
        $this->writer->flush();
    }

    /**
     * @param list<array{removed?: list<string|null>, added?: list<string>, patch?: string, base_hash?: string, result_hash?: string}> $versions from the oldest to the most recent
     */
    private function writeAttributeHistory(int $n, int $index, string $slug, ?string $locale, array $versions, ?string $operationId = null): void
    {
        $users = $this->skeleton->config->users;
        $time = $this->skeleton->timeOf($index);
        foreach ($versions as $v => $version) {
            $time = min($this->now, $time + mt_rand(60, 30 * 86400));
            $user = $users[($n + $v) % count($users)];
            $actor = match (($n + $v) % 12) {
                5 => AuditActorTypeEnum::OAuthClient,
                9 => AuditActorTypeEnum::System,
                default => AuditActorTypeEnum::User,
            };
            $this->writer->row('attribute_version', [
                'id' => $this->ids->next('attribute_version'),
                'workspace_id' => $this->workspaceId,
                'locale' => $locale,
                'removed' => array_map(static fn (?string $value): array => [
                    'value' => $value,
                    'position' => 0,
                    'origin' => Attribute::ORIGIN_HUMAN,
                    'originVendor' => null,
                    'originVendorContext' => null,
                    'originUserId' => $user['id'],
                    'confidence' => 1.0,
                    'locked' => false,
                    'annotations' => null,
                ], $version['removed'] ?? []),
                'added' => $version['added'] ?? [],
                'patch' => $version['patch'] ?? null,
                'base_hash' => $version['base_hash'] ?? null,
                'result_hash' => $version['result_hash'] ?? null,
                // The rank keeps the order of the versions whose date is capped to the end of the dataset
                'sequence' => $time * 1_000_000 + $v * 100_000 + mt_rand(0, 99_999),
                'created_at' => Rows::ts($time),
                'operation_id' => $operationId,
                'actor_type' => $actor->value,
                'user_id' => AuditActorTypeEnum::User === $actor ? $user['id'] : null,
                'user_name' => AuditActorTypeEnum::User === $actor ? $user['username'] : null,
                'client_id' => AuditActorTypeEnum::OAuthClient === $actor ? 'databox-indexer' : null,
                'asset_id' => $this->skeleton->assetId($index),
                'definition_id' => $this->definitionIds[$slug],
            ]);
        }
    }

    /**
     * Audits of the lists used by an attribute, in the format of AuditEntityListTask. Their measures are
     * drawn: the real ones are counted in the search index.
     */
    private function writeEntityListAudits(): void
    {
        $skeleton = $this->skeleton;
        $detector = new DuplicateTermDetector();

        foreach (['categories', 'tags', 'subjects', 'people'] as $key) {
            $list = $skeleton->entityLists[$key];
            $terms = [];
            foreach ($list['entities'] as $entity) {
                // No attribute takes the first level of the subjects
                if (0 !== $entity['status'] || $entity['placeholder'] || ('subjects' === $key && 0 === $entity['depth'])) {
                    continue;
                }
                $path = [];
                for ($parent = $entity['parent']; null !== $parent; $parent = $list['entities'][$parent]['parent']) {
                    if (!$list['entities'][$parent]['placeholder']) {
                        array_unshift($path, $list['entities'][$parent]['value']);
                    }
                }
                $terms[] = ['parentId' => null !== $entity['parent'] ? $list['entities'][$entity['parent']]['id'] : null, 'path' => $path] + $entity;
            }
            $duplicates = $detector->detect($terms);
            $duplicateIds = array_fill_keys(array_merge(...array_column($duplicates, 'ids')), true);
            $definitionCount = count(array_filter($skeleton->definitions, static fn (array $definition): bool => $key === $definition['list']));

            foreach ([$skeleton->ownerId, $this->user(1)] as $ownerId) {
                $summary = array_fill_keys(TermScorer::ALERTS, 0);
                $entries = [];
                foreach ($terms as $t => $term) {
                    $values = 0 === $t % 17 ? 0 : mt_rand(1, 400);
                    $examples = mt_rand(intdiv($values, 2), $values);
                    $accepted = mt_rand(0, min(30, $examples));
                    $declined = mt_rand(0, 12);
                    $similarity = $examples >= TermScorer::MIN_EXAMPLES ? mt_rand(4500, 9900) / 10000 : null;
                    $score = TermScorer::score($values, $examples, $accepted, $declined, $similarity, isset($duplicateIds[$term['id']]));
                    foreach ($score['alerts'] as $alert) {
                        ++$summary[$alert];
                    }
                    $entries[] = [
                        'id' => $term['id'],
                        'value' => $term['value'],
                        'path' => $term['path'],
                        'depth' => $term['depth'],
                        'values' => $values,
                        'examples' => $examples,
                        'accepted' => $accepted,
                        'declined' => $declined,
                        'similarity' => $similarity,
                        'diversity' => $score['diversity'],
                        'acceptance' => $score['acceptance'],
                        'score' => $score['score'],
                        'alerts' => $score['alerts'],
                    ];
                }

                $this->writer->row('entity_list_audit', [
                    'id' => $this->ids->next('entity_list_audit'),
                    'generated_at' => Rows::ts($this->recent(60)),
                    'report' => [
                        'version' => AuditEntityListTask::REPORT_VERSION,
                        'definitionCount' => $definitionCount,
                        'termCount' => count($entries),
                        'diversityMeasured' => true,
                        'thresholds' => [
                            'examplesTarget' => TermScorer::EXAMPLES_TARGET,
                            'minExamples' => TermScorer::MIN_EXAMPLES,
                            'sampleSize' => TermScorer::SAMPLE_SIZE,
                            'similarityNoDiversity' => TermScorer::SIMILARITY_NO_DIVERSITY,
                            'similarityFullDiversity' => TermScorer::SIMILARITY_FULL_DIVERSITY,
                            'similarityHeterogeneous' => TermScorer::SIMILARITY_HETEROGENEOUS,
                            'minDecisions' => TermScorer::MIN_DECISIONS,
                            'acceptanceLow' => TermScorer::ACCEPTANCE_LOW,
                            'weightExamples' => TermScorer::WEIGHT_EXAMPLES,
                            'weightDiversity' => TermScorer::WEIGHT_DIVERSITY,
                            'weightAcceptance' => TermScorer::WEIGHT_ACCEPTANCE,
                            'oneLetterMinLength' => DuplicateTermDetector::ONE_LETTER_MIN_LENGTH,
                        ],
                        'summary' => $summary,
                        'terms' => $entries,
                        'duplicates' => $duplicates,
                    ],
                    'owner_id' => $ownerId,
                    'list_id' => $list['id'],
                ]);
            }
        }
        $this->writer->flush();
    }
}
