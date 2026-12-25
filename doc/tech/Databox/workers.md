---
title: 'Workers'
---

# Databox workers

The asynchronous work of databox goes through Symfony Messenger transports (RabbitMQ
queues), consumed by the `databox-worker` containers. Each kind of processing has its own
transport, and each worker process consumes its transports in priority order, so that a
long job never delays a fast one: a 10-minute video rendition does not hold the
notifications back, and a bulk ingestion does not delay the upload of a single user,
while it still gets every idle process.

## Queues

| Transport        | Content                                                                                                                                                                                                                                   |
| ---------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `p1`             | Real time: indexing (`ESIndex`), live updates (Pusher), `AttributeChanged`, ACL and search updates, `Notify*Topic`, `AssetMove`…                                                                                                          |
| `p2`             | Standard: the light workflow jobs (default routing of `JobConsumer`), webhooks, notifications, e-mails, `DeployConfig`, `BasketUpdate`, `SyncBasket`, file deletions, asset deletions and restorations (`AssetsDelete`, `AssetsRestore`)… |
| `heavy`          | Computation, file transfers and slow external APIs: the jobs of the renditions built first, watermark, metadata reading, file analysis, blurhash, source downloads; heavy messages                                                        |
| `heavy_low`      | The heavy jobs that are not urgent: the jobs of the other renditions, faces, similarity, text extraction, Rekognition, Remove.bg, Happyscribe, Transcribe                                                                                 |
| `bulk`           | The light jobs of the workflows started by a bulk processing, the start of the workflows of the next asset of a workspace ingestion (`IngestNextWorkspaceAsset`), the asset creation of each asset import entry (`ImportAssetEntry`)      |
| `bulk_heavy`     | The heavy jobs (`queue: heavy`) of the workflows started by a bulk processing                                                                                                                                                             |
| `bulk_heavy_low` | The non urgent heavy jobs (`queue: heavy_low`) of the workflows started by a bulk processing                                                                                                                                              |
| `task`           | Bulk orchestrations (workspace ingestion, asset import dispatch, automations, operation tasks), `ESPopulate`, `IndexAllAssets`, `IndexAllCollections`, `DeleteWorkspace`                                                                  |

`IndexAllAssets` and `IndexAllCollections` only stay on `task` for every workspace: those of
one workspace (an access granted or revoked on it, a new owner) go to `heavy`. The permissions
are filtered in Elasticsearch, so a revoked access must not wait for the end of a populate.

The heavy messages outside of the workflows are the dynamic renditions
(`BuildDynamicRendition`), the story contact sheets, the image processing (`ProcessImageSet`),
the similarity embeddings, the face recognition messages, `RekognitionAnalyze`, `RemoveBgCall`,
the file imports (`ImportFile`, `PhraseanetDownloadSubdef`), the exports (`AssetExportProcess`),
the asset copies, the file analyses reevaluation, the indexing of a collection
(`IndexCollectionAssets`, `IndexCollectionBranch`) and the deletions and restorations of
collections (`DeleteCollection`, `CollectionsMoveToTrash`, `CollectionsRestore`). They all stay on
`heavy`, except the waveforms of the audio files stored before them (`ComputeFileWaveform`, sent by
`app:file:compute-waveforms`): not urgent, they go to `heavy_low` with the non urgent workflow jobs.

The deletions of assets (`AssetsDelete`) are light messages, on `p2`: at most 50 assets each when
requested from the API (see [Asset lifecycle](./asset-lifecycle.md#trash)). `AssetsRestore` shares
their queue: in another one, it could run after a deletion requested later.

An export (`AssetExportProcess`) downloads up to `EXPORT_DOWNLOAD_CONCURRENCY` files at once
(8 by default, `1` downloads them one by one); the rest of its processing (clipping, metadata
writing, archive, upload) stays sequential. The default is set in
`databox/api/config/services.yaml`; neither `.env` nor the compose files pass this variable to
the containers, so changing it requires adding it to the environment of the worker.

A message of `App\…` declares its transport with `#[MessengerMessage('…')]`; a message of a
shared bundle is routed in `databox/api/config/packages/messenger.yaml`. An external call
only goes to `heavy` when it is long (a file download, a slow AI API); a webhook stays on
`p2`.

### Workflow jobs

A job of a workflow is triggered by a `JobConsumer` message, routed to `p2` by default. A job
declares another transport with its `queue` key:

```yaml
jobs:
    border:
        # Downloads the file from the Uploader and stores it
        queue: heavy
        steps:
            - uses: App\Service\Workflow\Action\AcceptFileAction
```

A job built in PHP sets it with `Job::setQueue()`: `ImportSourceFileAction::createJob()` puts
the source import, added to the ingest runs whose source is to be imported, on `heavy`. The
jobs of the integrations get theirs from `WorkflowHelper::createIntegrationJob()` (`queue`
argument, see `App\Consumer\WorkerQueue`). The transport is resolved when the job is
triggered (`JobQueueResolverInterface` of the workflow library, `App\Service\Workflow\JobQueueResolver`
in databox) and passed to Messenger with a `TransportNamesStamp`.

The heavy jobs are split between two transports, so that the renditions everybody waits for
are built before the others, whatever the number of assets being ingested:

- the rendition jobs (`RenditionIntegration`) of the definitions marked "Build first"
  (`buildFirst`, set on the thumbnails by default), and of the definitions they are built from
  (their parents, up to the source), go to `heavy`; the other renditions (animated thumbnails,
  custom renditions…) go to `heavy_low`. With 1000 assets dropped at once, the 1000 thumbnails
  are built before the first animated thumbnail;
- the jobs of the AI integrations (similarity, face recognition, text extraction, Rekognition,
  Remove.bg, Happyscribe, Transcribe) go to `heavy_low`;
- the source import, the metadata reading, the file analysis, blurhash and the watermark stay
  on `heavy`: the other jobs need them.

This order only holds among the workflows already started: a worker finding `bulk_heavy`
empty takes a face recognition job even though other assets are still waiting for their
thumbnail. The workspace ingestion task (`ingest_workspace_assets`) starts the workflows of at
most `concurrency` assets at a time (10 by default, see
[Operation tasks](./operation-tasks.md)): an `IngestNextWorkspaceAsset` message, on `bulk`,
starts the workflows of the next asset when those of a previous one end. The thumbnails first
order only holds within these assets in progress, not across the whole workspace; in exchange,
a large workspace no longer floods the queues with the jobs of all its assets at once, and the
task ends with its last workflow.

The asset import follows the same split: `DispatchAssetImport` reads the instructions file on
`task` and dispatches one `ImportAssetEntry` per entry, on `bulk`, so that the assets are
created in parallel and an import never waits behind a long `task` orchestration (`ESPopulate`).
A remote inbox (`core.remote_inbox`) is polled on `p2` (`PollRemoteInbox`, a listing and a few
reads), and each of its files is transferred by the `ImportAssetEntry` of its entry, on `bulk`.

### Bulk origin

The jobs of a workflow started while a message of `task`, `bulk`, `bulk_heavy` or
`bulk_heavy_low` is handled (a workspace ingestion, an asset import entry, an automation) go to
`bulk_heavy` when their own queue is `heavy`, to `bulk_heavy_low` when it is `heavy_low`, to
`bulk` otherwise (`BulkOriginMiddleware` marks the handling, `JobQueueResolver` reads it). A job consumed from a bulk transport continues its workflow with
the same origin: the whole workflow stays on the bulk transports. A job retried from the admin,
or continued by a controller, goes back to its own queue.

Only the workflow jobs follow the bulk origin: the messages a bulk processing dispatches
directly (indexing, notifications, `ProcessImageSet`…) keep their own transport.

Nothing of this origin is persisted: a workflow started once the message is handled, by a
callback deferred to its end (`PostFlushStack` defers its callbacks to `TerminateStackListener`
when the flush happens inside a transaction), runs on the interactive queues.

### Workspace deletion

`DeleteWorkspace`, on `task`, purges a workspace already moved to the trash. Its assets, their
files and its collections are deleted in SQL by `WorkspaceContentPurger`, 1000 assets per
transaction, without loading an entity: neither the memory nor the length of a transaction grows
with the workspace. Nothing wraps the whole deletion in a transaction: a run that stops (a worker
restarted, a delivery timeout, a broker that stays down) leaves a workspace still in the trash,
partly emptied, and the next run (the redelivered message, or `app:workspace:delete`) only
deletes what is left.

The messages of a batch leave once it is committed:

- the objects of the storage are deleted by `DeleteFileFromStorage` messages of up to 1000 paths
  each, sent to `bulk` rather than `p2`, where the deletions of the files removed one by one go:
  a large workspace sends thousands of them, and each one may last longer than the delivery
  timeout of `p2`;
- `asset:delete` and `collection:delete` reach the webhooks listening to them, one message per
  object; the deletion of the attributes and of the renditions of these assets is not notified.

The documents of the workspace are removed from the search indexes by query, before and after
the purge, 50 000 documents per request: a request only answers once its documents are deleted,
and the client gives up after 30 seconds.

The foreign key checks of PostgreSQL make most of the time: count about 1000 assets per second
(16 minutes for the million assets of a [performance dataset](./perf-dataset.md), with their 4
million files and 27 million attribute values, plus a minute for the search indexes), well
within the timeout of `task`.

## Priorities

A `messenger:consume` process given several receivers goes back to the first one after each
handled message, and the AMQP transport fetches one message at a time (`basic_get`, no
prefetch): a free process always takes the most urgent message waiting among its receivers.
There is no RabbitMQ priority: a queue is consumed in order.

A message being handled is never interrupted, though: a process busy with a 10-minute rendition
of a bulk ingestion only looks at `p1` once it is done. So the processes are layered by what
they may be held by, each one listing every transport it may consume, the most urgent first:

| Program                                                | Held at most by                    |
| ------------------------------------------------------ | ---------------------------------- |
| `p1`                                                   | a real-time message                |
| `p1,p2,bulk`                                           | a light job, interactive or bulk   |
| `p1,p2,heavy,heavy_low,bulk,bulk_heavy,bulk_heavy_low` | a heavy job, interactive or bulk   |
| `task`                                                 | a bulk orchestration (may be long) |

In the heavy program, the interactive transports come before the bulk ones, and in each family
the jobs built first come before the low priority ones: an interactive animated thumbnail still
goes before a bulk thumbnail.

Without user activity, every process but `p1` and `task` works on the bulk transports. As soon
as an interactive message comes, the first process to be free takes it before any bulk one:
immediately for `p1`, after one light job at most for `p1,p2,bulk`.

`task` stays apart: an orchestration such as `ESPopulate` may run for hours, and keeping it
behind the bulk transports would delay the next bulk processing rather than speed it up.

## Delivery timeout

RabbitMQ expects a message to be acknowledged within the delivery acknowledgement timeout of its
queue (`consumer-timeout`); past it, it closes the channel of the worker and redelivers the message,
which is then handled again from the start. The server default is 30 minutes: the configurator
`configure` command sets a `consumer-timeout` policy per queue instead, on each application vhost
(`phrasea-consumer-timeout-<queue>`, priority 1), and a catch-all policy for the queues not listed
(`phrasea-consumer-timeout`, priority 0). A worker process handles one message at a time: the timeout
that applies is the one of the queue the message comes from.

| Transport        | Timeout | Longest handling covered                                                                  |
| ---------------- | ------- | ----------------------------------------------------------------------------------------- |
| `p1`             | 1 min   | none expected: a real-time message that lasts is abnormal                                 |
| `p2`             | 1 min   | light jobs, webhooks, e-mails, `DeployConfig`, asset deletions                            |
| `bulk`           | 1 h     | light jobs of the bulk processings, the file transfer of an `ImportAssetEntry`            |
| `heavy`          | 4 h     | renditions built first and their parents, source downloads, exports, collection deletions |
| `bulk_heavy`     | 4 h     | the same, in bulk                                                                         |
| `heavy_low`      | 4 h     | the other renditions (videos), AI integrations (transcription, text extraction…)          |
| `bulk_heavy_low` | 4 h     | the same, in bulk                                                                         |
| `task`           | 24 h    | orchestrations: `ESPopulate`, `IndexAllAssets`, `DeleteWorkspace`                         |
| any other        | 1 min   | catch-all                                                                                 |

Expose has a single transport, `p1`, at 10 minutes. The uploader has `p1` (commits,
acknowledgements) at 10 minutes, `p2` (URL downloads) at 30 minutes and `p3` (deletions,
notifications) at 1 hour. Their catch-all is 10 minutes.

A timeout must cover the longest handling of its queue. A rendition may chain several commands,
each one bounded by `DATABOX_MAX_RENDITION_BUILD_TIME` (1 hour by default): raising this bound may
require raising the timeouts of `heavy`, `heavy_low` and their bulk counterparts.

`RABBITMQ_CONSUMER_TIMEOUTS`, passed to the configurator, overrides these defaults: entries separated
by spaces, `<application>/<queue>=<seconds>`, `<application>/*=<seconds>` for the catch-all, `0` for no
policy (the server default applies), e.g. `databox/heavy_low=28800 expose/p1=7200`. A queue not listed
above gets its own policy. An unknown application or an invalid entry makes `configure` fail. The
policies of the entries set to `0` or removed are deleted on the next `configure`.

- **A new transport gets its default timeout in
  `configurator/src/Configurator/Vendor/RabbitMq/ConsumerTimeouts.php`**; otherwise the catch-all
  applies.
- The `consumer-timeout` policy key requires RabbitMQ 3.12 or later: on an older server, `configure`
  prints a warning and sets no policy, so `RABBITMQ_CONSUMER_TIMEOUTS` has no effect and the server
  default applies to every queue. Raise `consumer_timeout` in `rabbitmq.conf` to cover the longest
  handling.
- Without `CONFIGURATOR_CONFIGURE_RABBITMQ`, the configurator sets no policy: set them yourself, or
  `consumer_timeout` in `rabbitmq.conf`.
- Only one policy applies to a queue, the one with the highest priority: a policy of your own with a
  higher priority on these queues must include `consumer-timeout`.

## Worker processes

The worker image starts one supervisor program per entry of `WORKER_PRIORITIES` (separated by
spaces):

- an entry lists its receivers, separated by `,`, in priority order;
- an optional `:N` suffix sets its number of processes (1 by default, an integer >= 1);
- the program is named after its receivers joined by `-` (`messenger-consume-p1-p2-bulk`).

The databox default is `p1 p1,p2,bulk p1,p2,heavy,heavy_low,bulk,bulk_heavy,bulk_heavy_low task`:
4 programs of one process each. To give more room to the bulk processings, raise the number of
processes of the heavy program (`p1,p2,heavy,heavy_low,bulk,bulk_heavy,bulk_heavy_low:3`) rather
than adding programs that skip `p1`.
`scheduler_main` stays the only entry of the scheduler containers.

Every process has its own `PHP_MEMORY_LIMIT`; the container shares
`DATABOX_WORKER_MEMORY_LIMIT` between them. Raise it with the number of processes.

Before starting supervisor, a worker container (databox, expose and uploader) waits for RabbitMQ
to accept a connection to its vhost (`RABBITMQ_VHOST`): on a fresh install the vhost only exists
once the configurator has run. `WORKER_RABBITMQ_WAIT_TIMEOUT` bounds the wait, in seconds (300 by
default): past it, the container exits in failure and is restarted. `0` starts without waiting.

### Temporary files

The files the workers download or build (sources, renditions, transcripts, export archives, clips,
the working directories and remote file cache of the rendition factory) go to `/tmp/databox`
(parameter `app.tmp_dir`), and are deleted once used, on failure too. A process killed in the
middle of a message (OOM, time limit, deployment) leaves its files there: each worker process,
when it starts, deletes the entries of this directory older than 24 hours
(`TemporaryFilesPurgeListener`). The rest of `/tmp` is never touched; the external tools
(ImageMagick, ffmpeg, LibreOffice, exiftool) keep their own temporary files
(`IMAGEMAGICK_POLICY_TEMPORARY_PATH`, `TMPDIR`).

### Splitting the deployments

The queues can be consumed by different deployments, e.g. with Helm:

- a light deployment, `WORKER_PRIORITIES=p1 p1,p2,bulk task`, with little memory and several
  replicas;
- a heavy deployment, `WORKER_PRIORITIES=p1,p2,heavy,heavy_low,bulk,bulk_heavy,bulk_heavy_low:2`,
  with more memory (ffmpeg, ImageMagick, exiftool).

Every transport must be consumed by at least one deployment: the messages of a transport
nobody consumes pile up in RabbitMQ.
