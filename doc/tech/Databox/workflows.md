---
title: 'Workflows'
---

# Workflows

A workflow is the chain of asynchronous jobs Databox runs on an asset: the ingest of a new
source file (source import, content check, metadata, renditions, AI integrations…), the
reaction to an attribute change, the reception of a file from the Uploader. Each run is
recorded with the state of every job, can be followed live, and its jobs can be rerun.

## Concepts

| Term        | Meaning                                                                                                                                                         |
| ----------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Definition  | A YAML file of `databox/api/config/workflows/` (the root jobs), completed at run time by the jobs of the integrations of the workspace.                         |
| Event       | What starts a definition (`on:`), with typed inputs: `asset_ingest`, `attributes_update`, `incoming_uploader_file`.                                             |
| Run         | A `WorkflowState` (`workflow_state` table, entity `App\Entity\Workflow\WorkflowState`): the event, its inputs, the context (`initiatorId`), the asset, a status. |
| Job         | A unit of work with `steps`, `needs`, an optional `if`, a `queue`. Each execution of a job is a `JobState` (`job_state` table).                                  |
| Stage       | The jobs whose needs are all in the previous stages, computed by the planner (`Alchemy\Workflow\Planner\WorkflowPlanner`). A circular `needs` is refused.       |
| Action      | The PHP service a step `uses` (`Alchemy\Workflow\Executor\Action\ActionInterface`).                                                                             |

The engine is the `lib/php/workflow` library (`Alchemy\Workflow\WorkflowOrchestrator`); the
`lib/php/workflow-bundle` bundle stores the states with Doctrine
(`Alchemy\WorkflowBundle\Doctrine\DoctrineStateRepository`), triggers the jobs through
Messenger (`Alchemy\Workflow\Message\JobConsumer`) and pushes their updates (Pusher).

## Shipped definitions

| File                          | Name (`name:`)           | Event                    | Root jobs                                                                                                                                    |
| ----------------------------- | ------------------------ | ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------- |
| `asset-ingest.yaml`           | `asset-ingest`           | `asset_ingest`           | none in the file: the jobs of the integrations (the content check is the [Content Check integration](./integration/01_integrations.md#content-check-integration-corecontent_check)), preceded by `import_source` (download of a source referenced by URL, `queue: heavy`) added in PHP when `importSource` is true, see below |
| `attributes-update.yaml`      | `attributes-update`      | `attributes_update`      | none: only the jobs of the integrations                                                                                                      |
| `incoming-uploader-file.yaml` | `incoming-uploader-file` | `incoming_uploader_file` | `border` (fetches the file from the Uploader, `queue: heavy`), then `uploader_ack` and `assign_file_to_asset`                                |

Event inputs:

| Event                    | Inputs                                                                                                                      |
| ------------------------ | --------------------------------------------------------------------------------------------------------------------------- |
| `asset_ingest`           | `assetId`, `workspaceId` (required), `importSource` (`bool`: the source file was to be imported when the run was triggered) |
| `attributes_update`      | `attributes` (array of attribute definition IDs), `assetId`, `workspaceId` (required, typed)                                |
| `incoming_uploader_file` | `baseUrl`, `assetId` (Uploader asset), `userId`, `token` (required), `workspaceId`, `collectionId`, `storyCollectionId`     |

A missing required input, or an input of another type than its `type`, makes the dispatch
fail (`Alchemy\Workflow\Validator\EventValidator`).

`import_source` is not written in `asset-ingest.yaml`: it is built by
`ImportSourceFileAction::createJob()` (`if` = `ImportSourceFileAction::evaluateIf`,
`continue-on-skip`, `queue: heavy`) and only part of the `asset-ingest` runs whose source file
was to be imported (`File::isImportPending()`) when they were triggered.
`AssetIngestWorkflowEvent::createEvent()` freezes it in the `importSource` input, and
`IntegrationWorkflowRepository` prepends the job to the definition of the run when the input
is `true`, every integration job without needs (the Content Check job, in a workspace whose
integrations need it) then needing it. Otherwise, including for an event without the input
(triggered before it existed), the run has no import job. The definition is built from the
event of the run, never from the current source, since it is reloaded at each step (after the
import, the source is no longer pending). A run that has the job still skips it when there is nothing left to import by the
time it runs (e.g. a rerun): the integrations still run.

### Jobs of the integrations

`asset-ingest` and `attributes-update` are root workflows: for a workspace, they are run as
`asset-ingest:{workspaceId}` and `attributes-update:{workspaceId}`, built by
`App\Service\Workflow\IntegrationWorkflowRepository`:

- every workspace integration implementing `App\Integration\WorkflowIntegrationInterface`
  adds its jobs (`getWorkflowJobDefinitions()`), in the order the integrations were
  created; an integration may only add jobs for some events (Read Metadata only on
  `asset_ingest`);
- each job is built by `App\Integration\WorkflowHelper::createIntegrationJob()`: its ID is
  `{integration name}:{workspace integration ID}[:{suffix}]`, its name the name of the
  integration (or its display name) followed by the suffix name, its `integrationId` input
  is set, its queue is given by the `queue` argument (see `App\Consumer\WorkerQueue`), and an
  action implementing `App\Integration\IfActionInterface` becomes its `if`
  (`{Action}::evaluateIf`);
- the jobs of an integration are always `continue-on-error`: a failing integration does
  not stop the others;
- the **needs** of a workspace integration (other integrations that must run before it) are
  turned into job needs; an integration implementing
  `App\Integration\FilterNeedIntegrationInterface` may keep only some jobs of the needed one;
- a job without needs gets every job of the definition (the file, plus `import_source` when
  the run has it) as needs: in `asset-ingest`, no integration runs before `import_source` when
  the run has it. The `asset-ingest` file has no job of its own: an integration runs after the
  content check only when it needs the Content Check integration of the workspace (see
  [Refused source files](#refused-source-files));
- the jobs of a disabled integration are marked disabled (**Integration is disabled**),
  and so are the jobs needing a disabled job (**Dependency is disabled**,
  `Alchemy\Workflow\Normalizer\DisabledNeedNormalizer`). A disabled job is never triggered
  and does not count in the progress.

`incoming-uploader-file` is not a root workflow: it gets no integration job.

See [Integrations](./integration/01_integrations.md) for the integrations themselves and
[Renditions](./Renditions.mdx) for the rendition jobs.

## Definition format

```yaml
name: incoming-uploader-file    # unique: runs reload their definition by this name

on:
    incoming_uploader_file:
        inputs:
            baseUrl:
                required: true
            assetId:
                required: true
            workspaceId:
                required: false

jobs:
    border:
        queue: heavy
        steps:
            -   id: accept_file
                uses: App\Service\Workflow\Action\AcceptFileAction
        outputs:
            assetId: ${{ steps.accept_file.outputs.assetId }}

    assign_file_to_asset:
        needs: [ border ]
        steps:
            -   uses: App\Service\Workflow\Action\AssignSourceFileToAssetAction
        with:
            assetId: ${{ jobs.border.outputs.assetId }}
```

| Key                      | Effect                                                                                                                                                                                                                                       |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `name`                   | Required. A run only stores this name and reloads the definition by it (to plan the next jobs, to rerun one, to show the graph): keep it unique among the files, and keep a run name stable, otherwise its pending runs cannot continue. |
| `on`                     | The events starting the workflow and their `inputs` (`required`, `type`).                                                                                                                                                                    |
| `env`                    | Variables of the workflow, readable as `env` in the expressions.                                                                                                                                                                             |
| `jobs.{id}.name`         | Label of the job (its ID by default).                                                                                                                                                                                                        |
| `jobs.{id}.needs`        | Jobs that must end first. A need is satisfied by a `success`, or by a `skipped` job marked `continue-on-skip`.                                                                                                                               |
| `jobs.{id}.if`           | Condition (Symfony ExpressionLanguage over `inputs`, `env`, `jobs`, `steps`). `Class::method` calls the method of that action with the job context. Not met, the job is `skipped`.                                                           |
| `jobs.{id}.continue-on-skip` | A skipped job still satisfies the needs of its dependents. Without it, the dependents of a skipped job never run.                                                                                                                        |
| `jobs.{id}.continue-on-error` | A failing job does not end the workflow in failure right away: the jobs not needing it go on.                                                                                                                                          |
| `jobs.{id}.retry-on-interruption` | `false`: a job interrupted while running (a worker killed or restarted) fails for good instead of being retried. `true` by default. See [Transient errors and automatic retries](#transient-errors-and-automatic-retries). |
| `jobs.{id}.queue`        | Messenger transport of the job (`heavy`, `heavy_low`…); `p2` by default. See [Databox workers](./workers.md#workflow-jobs).                                                                                                                  |
| `jobs.{id}.with`         | Inputs of the job, merged over the event inputs.                                                                                                                                                                                             |
| `jobs.{id}.outputs`      | Values exposed to the other jobs (`jobs.{id}.outputs.{key}`).                                                                                                                                                                                |
| `jobs.{id}.steps`        | The steps, run in order: `uses` (an action service, by class name) or `run` (a script for the `bash` or `php` executor), with `id`, `name`, `with`, `continue-on-error`.                                                                     |

Dynamic values are written `${{ expression }}`, as in `incoming-uploader-file.yaml`:

```yaml
    assign_file_to_asset:
        needs: [ border ]
        steps:
            -   uses: App\Service\Workflow\Action\AssignSourceFileToAssetAction
        with:
            assetId: ${{ jobs.border.outputs.assetId }}
            fileId: ${{ jobs.border.outputs.fileId }}
```

A condition written by a user (the `if` of a workspace integration, which also gets the
`asset` variable) may only call getters (`get…`, `is…`, `has…`): any other method call is
refused (`ExpressionParser::evaluateCondition()`).

The definitions are compiled into the Symfony cache (`var/cache/{env}/workflows`,
`Alchemy\WorkflowBundle\Loader\KernelCacheLoader`): outside of debug mode, a changed YAML
file is only read after a cache clear. The directory is set by `alchemy_workflow.workflows_dirs`
(`%kernel.project_dir%/config/workflows` by default).

## Triggers

| Source                                                                                                          | Workflow                         | Initiator (`initiatorId`)           |
| --------------------------------------------------------------------------------------------------------------- | -------------------------------- | ----------------------------------- |
| A new source file assigned to an asset (`App\Service\Asset\AssetManager::assignNewAssetSourceFile()`, after the flush): upload, import, Uploader, `app:workflow:trigger-asset-ingest` | `asset-ingest:{workspaceId}`     | owner of the asset                  |
| `PUT /assets/{id}/trigger-workflow` (**Trigger workflow again**, **Run a new workflow**)                         | `asset-ingest:{workspaceId}`     | the user or OAuth client            |
| The **Run the workflow** action of a saved search automation (`trigger_workflow`, see [Automations](./automations.md)) | `asset-ingest:{workspaceId}` | owner of the saved search           |
| The **Ingest workspace assets** operation task, `app:workspace:ingest-assets`                                    | `asset-ingest:{workspaceId}`     | owner of the task, or of the asset  |
| `app:file:unblock-analyses` (a file analysis left pending, see [File analyzers](./FileAnalyzers.mdx))            | `asset-ingest:{workspaceId}`, or a rerun | owner of the asset          |
| An attribute change (`AttributeChanged` message, `App\Consumer\Handler\Asset\AttributeChangedEventHandler`)       | `attributes-update:{workspaceId}` | author of the change               |
| A commit of the Uploader integration (`IngestUploaderCommitHandler`), one run per uploaded file                   | `incoming-uploader-file`         | none (`userId` input)               |
| The admin action **Trigger Ingest** of an asset (EasyAdmin)                                                       | `asset-ingest:{workspaceId}`     | the admin                           |

`PUT /assets/{id}/trigger-workflow` answers **409** while an ingest run of the asset is still
started ("A workflow is already running on this asset, cancel it to run a new one"). The other
sources do not check it.

The `assign_file_to_asset` job of `incoming-uploader-file` assigns the received file to the
asset, which starts its `asset-ingest` run: an upload shows two runs, **Upload** then
**Ingest**.

A job of a bulk processing (operation task, automation, asset import) is routed to the bulk
transports: see [Bulk origin](./workers.md#bulk-origin).

## Execution

- Starting a run persists it, then triggers every job whose needs are satisfied, one
  `JobConsumer` message each. When a job ends, the worker continues the run: it triggers the
  jobs that became ready (`WorkflowOrchestrator::continueWorkflow()`, under a lock of the run).
- A job message whose job is no longer `triggered` is ignored when it is `cancelled`; a job
  message of a deleted run is dropped (the runs are deleted with their asset).
- A job failing with a transient error is retried by Messenger, and a job interrupted while
  running is retried when its message is delivered again: see
  [Transient errors and automatic retries](#transient-errors-and-automatic-retries).
- A step may keep its job `running` (`RunContext::retainJob()`): the job is ended later by
  `WorkflowOrchestrator::continueJob()`, from a callback (Phraseanet renditions, moderation).
- The run ends once every enabled job of every stage is over: `success`, or `failure` if a
  job failed. A failing job without `continue-on-error` ends it in `failure` right away. A job
  whose dependency failed or was skipped without `continue-on-skip` is never triggered: it
  shows as **Not started**.

### Statuses

| Run status  | Value | Job status  | Value |
| ----------- | ----- | ----------- | ----- |
| `started`   | `0`   | `triggered` | `0`   |
| `success`   | `1`   | `success`   | `1`   |
| `failure`   | `2`   | `failure`   | `2`   |
| `cancelled` | `3`   | `skipped`   | `3`   |
|             |       | `running`   | `4`   |
|             |       | `error`     | `5`   |
|             |       | `cancelled` | `6`   |
|             |       | `retrying`  | `7`   |

`retrying` is the status of a job that failed with a transient error and waits for its next
attempt: like `running`, it is not over, so the run stays `started` and its dependents wait.

`error` is the status of a job whose `if` could not be evaluated ("Error while evaluating if
condition: …"): it does not end the run, which stays `started` until the job is rerun or the
run cancelled.

### Skip reasons

A skipped job carries its reason (`skipReason`), shown in the job panel:

- the `if` returned false: the reason set by the action, or `Condition not met: {if}`;
- `No source file import pending` (`import_source`, in a run whose source was to be imported
  but no longer is when the job runs), `Asset has no source file`,
  `Source file has a private path and cannot be fetched`, `Asset is not a story` (rendition
  generated from a story), and the reasons of each integration action (`getSkipReason()` of
  `App\Integration\AbstractIntegrationAction`);
- `Integration condition not met: {if}` when the `if` of the workspace integration is false;
- the message of an exception implementing `Alchemy\Workflow\Exception\JobSkipExceptionInterface`
  thrown by a step (`PrivateFileException`, `RenditionBuildException`).

### Refused jobs

A step throwing an exception implementing `Alchemy\Workflow\Exception\JobRefusalExceptionInterface`
(`FileNotProcessableException`: a file whose content was rejected or whose analysis failed) ends
the job in failure with the message of the exception as its only error, logged as a warning: an
expected refusal, not a bug reported to Sentry. Any other exception adds its message and trace to
the errors of the job and is logged as an error.

### Refused source files

`import_source` (when the run has it) fails when the downloaded file is refused (the asset goes
to quarantine) or no longer exists; the job of the
[Content Check integration](./integration/01_integrations.md#content-check-integration-corecontent_check)
fails when the content of the source does not match an allowed type (unless an admin bypassed
the analysis). Every integration job needs `import_source` when the run has it, directly or
through its needs; only the integrations that need the Content Check integration wait for the
check: those never process a refused file. A workspace created from the administration gets the
Content Check integration, needed by its default integrations; an integration added afterwards
must declare it in its needs. See [Quarantine](./quarantine.md).

### Transient errors and automatic retries

A failed job carries `retryable`: `true` when its error is transient (it may succeed if the job
runs again), `false` when it is final. The error, and each previous exception of its chain until
one gives a verdict, is classified by `Alchemy\Workflow\Executor\JobErrorClassifier`
(service `Alchemy\Workflow\Executor\JobErrorClassifierInterface`, to decorate or replace):

| Transient (`retryable: true`)                                                                                         | Final (`retryable: false`)                                                     |
| --------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ |
| `Alchemy\Workflow\Exception\RetryableJobExceptionInterface`, Messenger `RecoverableExceptionInterface`               | `Alchemy\Workflow\Exception\UnrecoverableJobExceptionInterface`, Messenger `UnrecoverableExceptionInterface` |
| RabbitMQ unreachable (Messenger `TransportException`, `AMQPConnectionException`, `AMQPChannelException`)              | a [refused job](#refused-jobs) (`JobRefusalExceptionInterface`)                |
| database deadlock, lock wait timeout or lost connection (DBAL `RetryableException`, `ConnectionException`)            | a step ending the job in failure without exception                             |
| HTTP: network error, 5xx answer, 429 answer (HttpClient)                                                              | HTTP: any other 4xx answer                                                     |
| S3: network error, 5xx or 429 answer (`AwsException`, also as the previous exception of a Flysystem one)              | an error of the `if` evaluation (`error` status)                               |
| lock not obtained (Lock `LockConflictedException`, `LockAcquiringException`)                                          | any other exception                                                            |

When the job message comes from a transport consumed by a worker (not `sync://`), a transient
failure sets the job `retrying` and throws `Alchemy\Workflow\Exception\JobRetryException` out
of the handler: Messenger sends the message again after the delay of the `retry_strategy` of the
transport. The new delivery creates the next attempt of the job: a new job state with the same
inputs, `attempt` one more, and the previous state turns `failure` (`retryable: true`). Once the
retries are exhausted, the job ends in `failure` (`retryable: true`), the run continues
(`Alchemy\Workflow\Message\JobRetryExhaustedListener`), and the message goes to the `failed`
transport; retrying it from there (administration, **Messenger Failed Events**) only continues the run,
without running the job again: use the [bulk retry](#retrying-the-retryable-failures-in-bulk).
A final error, or a transient one handled synchronously, ends the job in `failure`
right away.

The retries follow the Messenger `retry_strategy` of each transport (by default 3 retries, after
1, 2 and 4 seconds). To change it, in `databox/api/config/packages/messenger.yaml`:

```yaml
framework:
    messenger:
        transports:
            heavy:
                dsn: '%alchemy_messenger.amqp_transport_dsn%/heavy'
                options: '%alchemy_messenger.amqp_transport_options%'
                retry_strategy:
                    max_retries: 5
                    delay: 10000    # ms before the first retry
                    multiplier: 3   # 10 s, 30 s, 90 s…
                    max_delay: 600000
```

A job message delivered again while its job is still `running` means that the worker handling it
was interrupted (killed, restarted, out of memory): the job fails with the error
`Job interrupted`, which is transient, and is retried like above, unless its definition sets
`retry-on-interruption: false` (a job that must not run twice), in which case it ends in
`failure` and the run continues. A job kept `running` by its step (`retainJob()`) is waiting
for its callback, not interrupted: its message is ignored. A `running` or `retrying` state
replaced by a rerun since is cancelled when its message comes back.

The `attempt` of a job state starts at `1` at each trigger or rerun; the `number` of the state
counts every execution of the job in the run, attempts included.

#### Why Messenger retries the jobs

The automatic retries belong to Messenger, not to `WorkflowOrchestrator`:

- the delay between two attempts is a delayed redelivery of the message by the broker. The
  orchestrator can only trigger a job right away, and retrying a transient error without waiting
  rarely helps;
- a worker interrupted while running a job can only be detected through the redelivery of its
  unacknowledged message by the transport.

Hence the limits:

- only the jobs triggered by `Alchemy\Workflow\Trigger\MessengerJobTrigger` and consumed by a
  worker are retried. With `RuntimeJobTrigger` (the tests of `lib/php/workflow`),
  `SymfonyConsoleJobTrigger` or a `sync://` transport, a transient failure ends the job in
  `failure` (`retryable: true`) right away, and only the
  [bulk retry](#retrying-the-retryable-failures-in-bulk) runs it again. Databox always triggers
  its jobs through Messenger;
- the number of retries and their delays are set per transport (`retry_strategy`), not per job:
  a job that needs other ones goes on a transport of its own (`jobs.{id}.queue`);
- `JobRetryExhaustedListener` handles a `WorkerMessageFailedEvent`, an event of the Messenger
  worker. It ends the job in failure once the retries are exhausted.

#### Retrying the retryable failures in bulk

The jobs whose last state is a `failure` with `retryable: true` (retries exhausted, transient
error handled synchronously, failures from before the classification flagged by the migration:
`Job timeout error`, `Could not connect to the AMQP server`) can be retried all at once, in the
runs that were not cancelled:

- `POST /workspaces/{id}/workflows/retry-retryable-jobs` (`EDIT` on the workspace): the jobs of
  the runs of the workspace; answers **202** with `{"count": n}`, the number of jobs to retry;
- the MCP tool `retry_retryable_jobs` (same endpoint);
- the administration, **Job States** → **Retry all retryable failures** (every workspace), and the
  batch action **Retry failed jobs** on the selected job states (only the `failure` ones are retried).

The retries run in the background (`App\Consumer\Handler\Workflow\RetryRetryableJobs` on
`p2`, by batches of 100 runs, `WorkflowOrchestrator::retryRetryableJobs()` for each), like
**Retry job**: the job is triggered again with a new state, and the run goes back to `started`.
Each request is written to the [audit log](./audit-log.md) (**Retryable workflow jobs retried**,
with the `count`).

## Run numbering

- A run gets a `number`: its rank among the runs of the same workflow name on the same asset,
  from `1` (`App\Doctrine\Listener\WorkflowStateListener`). The client titles it after the
  workflow and this number: **Ingest #2**, **Attributes update #1**, **Upload**.
- A job state gets a `number` too: `0` for the first execution of the job in the run, then one
  more at each rerun. Only the last state of each job is shown.

## Rerunning a job

`POST /workflows/{id}/jobs/{jobId}/rerun` (`App\Api\Processor\RerunWorkflowJobProcessor`)
triggers the job again with a new job state (input `rerun: true`), if the job already has a
state in the run and is not disabled; the run goes back to `started`. The jobs already run
after it are not rerun; the jobs that had not run yet are triggered once it succeeds. The
client offers **Rerun** on a job that is over (not **Triggered**, **Running** nor
**Retrying**).

In the administration, a job state offers **Retry job** when it failed
(`WorkflowOrchestrator::retryFailedJobs()`, `failure` and `error` jobs) and **Rerun job**
otherwise.

## Cancelling a workflow

`POST /workflows/{id}/cancel` (`App\Api\Processor\CancelWorkflowProcessor`) sets the run to
`cancelled` and its `triggered`, `running` and `retrying` jobs to `cancelled`: their pending messages are
ignored and no other job is triggered. A step already running is not interrupted. A run already
ended, or failed, is left as it is. The client offers **Cancel** while the run is `started`; the
administration offers **Cancel Workflow** on a started run and **Cancel job** on a running job
(which cancels its whole run).

## API

| Method and path                            | Security                         | Response                                                                                         |
| ------------------------------------------ | -------------------------------- | ------------------------------------------------------------------------------------------------ |
| `GET /workflows`                           | authenticated                    | Summaries, the last started first: `id`, `name`, `type`, `status`, `number`, `eventName`, `startedAt`, `endedAt`, `duration`, `assetId`, `assetName`, `workspaceId`, `operationTaskId`, `progress`. Filters and sorts below. |
| `GET /workflows/{id}`                      | `READ` on the run                | The dump: `id`, `name`, `status`, `number`, `asset` (`id`, `name`), `event` (`name`, `inputs`), `context`, `startedAt`, `endedAt`, `duration`, and `stages[].jobs[]` (`jobId`, `name`, `needs`, `if`, `with`, `disabled`, `disabledReason`, then, once triggered, `stateId`, `status`, `number`, `attempt`, `retryable` (once failed), `inputs`, `outputs`, `triggeredAt`, `startedAt`, `endedAt`, `duration`, `skipReason`, `errors`). |
| `POST /workflows/{id}/jobs/{jobId}/rerun`  | `EDIT` on the run                | The dump.                                                                                        |
| `POST /workflows/{id}/cancel`              | `EDIT` on the run                | The dump.                                                                                        |
| `PUT /assets/{id}/trigger-workflow`        | `EDIT` on the asset              | The asset; 409 while an ingest of the asset runs.                                                |
| `POST /workspaces/{id}/workflows/retry-retryable-jobs` | `EDIT` on the workspace | 202, `{"count": n}`: see [Retrying the retryable failures in bulk](#retrying-the-retryable-failures-in-bulk). |

The list returns every run to an admin; the other users only get the runs of the assets they
can edit, and must filter on them (`?asset=`). The other filters only narrow that set:

| Parameter                                  | Filter                                                                                                   |
| ------------------------------------------ | -------------------------------------------------------------------------------------------------------- |
| `asset` (or `asset[]`)                     | The runs of an asset (ID or IRI).                                                                        |
| `status` (or `status[]`)                   | `0` started, `1` success, `2` failure, `3` cancelled.                                                    |
| `type` (or `type[]`)                       | The workflow, the run name without its `:` suffix: `asset-ingest`, `attributes-update`, `incoming-uploader-file`, `test`… |
| `workspace` (or `workspace[]`)             | The runs of a workspace (UUID).                                                                          |
| `operationTask` (or `operationTask[]`)     | The runs started by an [operation task](./operation-tasks.md) (UUID), e.g. a workspace ingestion.       |
| `startedAt[after]`, `startedAt[before]`    | Bounds of the start date, both included (ISO 8601; without offset, the server time zone).               |
| `order[startedAt]`, `order[endedAt]`       | `asc` or `desc`; the last started first by default. The runs starting or ending at the same second are ordered by `id`, in the same direction, so that pages never overlap. |

An invalid UUID, date or order answers 400. Sorting on `endedAt` follows the PostgreSQL order of
`NULL`: the runs without end date (started, cancelled before ending) come first in `desc`, last
in `asc`.

`type`, `workspaceId` and `operationTaskId` are columns of `workflow_state`, written when the
run is saved: the type and the workspace from the run name (`asset-ingest:{workspaceId}`), or
the `workspaceId` input of its event, the task from the `operationTaskId` of its context. The
runs saved before those columns were filled by the migration with the same rules.

`progress` is only set on the started runs: `total` (the jobs of the definition, the disabled
ones left out), `done` (the jobs over, whatever their outcome), `failed` (in failure or error),
`running` (the names of the triggered, running or retrying jobs). It is computed from the current
definition of the run, loaded once per definition and event for the whole page, and the last
states of the jobs of the page, read in one query; `null` when the definition can no longer be
loaded.

The dump is computed from the current definition of the run name
(`App\Api\Serializer\Normalizer\WorkflowStateDumpNormalizer`): the jobs of an integration added
since the run started show as not started. The jobs having a state in the run but no longer
part of its definition (a removed integration, the `import_source` job written in the YAML of
5.0) are dumped apart in `missingJobs` (same fields as a job, plus `missing: true`, the key being
omitted when there is none): the client shows them in a **Missing jobs** column, without
**Rerun**.

Triggering, rerunning and cancelling are written to the [audit log](./audit-log.md) on the
asset (**Workflow triggered**, **Workflow job rerun**, **Workflow cancelled**).

## Realtime

| Channel                      | Event             | Payload                 | When                                                        |
| ---------------------------- | ----------------- | ----------------------- | ----------------------------------------------------------- |
| `private-workflow-{id}`      | `job_update`      | `jobId`, `status`       | a job state is saved                                        |
| `private-workflow-{id}`      | `workflow_update` | `status`                | the status of the run is saved (start, end, rerun, cancel)  |
| `private-asset-{assetId}`    | `workflow_update` | empty                   | a run of the asset starts or changes status (not `Upload`)  |
| `private-asset-{assetId}`    | `asset_ingested`  | empty                   | an ingest run of the asset ends in `success` or `failure`   |

Subscribing to `private-workflow-{id}` requires `READ` on the run
(`App\Realtime\EntityChannelAuthorizer`); the asset channel only requires `READ` on the asset,
hence its empty payloads: the client reloads the runs it may read.

The run channel events are pushed synchronously, from the job itself, by
`Alchemy\WorkflowBundle\Listener\PusherListener`, and `asset_ingested` by
`App\Listener\AssetIngestWorkflowListener`: an unreachable Pusher server is only logged, never
failing the job, and nothing is pushed when no Pusher host is configured. The `workflow_update`
event of the asset channel goes through a `PusherMessage` on `p1`
(`App\Listener\AssetWorkflowRealtimeListener`). See [Realtime](./realtime.md).

## Client screens

- **Asset panel → Workflow** tab (`features/assets/manage/tabs/AssetWorkflowTab.tsx`): the
  runs of the asset, the last one first (title, start and end, status, **View**), and
  **Trigger workflow again**; **No workflow ran for this asset** when empty.
- **Run** (`/workflows/[id]`, `/workflows/[id]/jobs/[jobId]` for a selected job, opened as a
  dialog over the current page): the runs of the asset on the left (**Runs**, with **Run a new
  workflow**), the graph of the jobs by stage, the job panel on the right (**Status**,
  **Duration**, **#**, **Attempt** from the second one, **Started at**, **Ended at**, **Job ID**, **Depends on**,
  **Condition**, **Inputs**, **Outputs**, **Errors**, the skip or disabled reason, **Temporary error (can be retried)** or **Final error** on
  a failed job, **Rerun**,
  and **Edit integration** for a job of an integration). The header shows the asset, the
  dates, the duration, the event, **Refresh**, **Cancel**, and **Show details** (event
  inputs, **Context**). The screen follows the `private-workflow-{id}` events. Closing it leads
  back to the asset, on its Workflow tab, unless it was opened from the **Workflows** list.
- **Progress card** (`features/workflows/AssetWorkflowProgress.tsx`), over the media in the
  asset viewer and in the asset preview of the lists: the last run of the asset while it is
  `started` (a progress bar, **`{done}`/`{total}` jobs**, **Running:** with the names of the
  running jobs), then its status and end date when it ended in failure or was cancelled; a
  successful run hides it. In the viewer, an icon (**Open the run**) opens the run. The jobs
  over count whatever their outcome, the disabled ones are left out.
- **Workflows** (`/admin/workflows`, settings menu → **Workflows**, admins): every run of the
  instance, filtered by **All**, **Started**, **Success**, **Failure**, **Cancelled**
  (`?status=`), **Type** (`?type=`), **Workspace** (`?workspace=`), **Started from** /
  **To** (`?from=`, `?to=`, days in the browser time zone) and sorted by **Sort** (`?sort=`:
  `started_desc` by default, `started_asc`, `ended_desc`, `ended_asc`); **Clear filters**
  resets them all. `?task=` shows the runs of an operation task, as a **Task** chip leading to
  the task (**Started by the task …**), removable. The filters live in the URL (`features/workflows/workflowFilters.ts`):
  closing a run opened from the list comes back to the same filters. Each row shows the
  workspace, the asset and, while the run is started, its progress (**`{done}`/`{total}`
  jobs**, **Running:**). The list refreshes itself every 5 seconds while it shows started runs
  (or the **Started** filter), up to three loaded pages; beyond, it waits for **Refresh** (**Not
  refreshed automatically beyond 3 pages**).
  **Load more** loads the next page.

The administration (EasyAdmin) has **Workflows → Workflow States** and **Job States**: filters
on status, name, asset, initiator and dates (**Job States**: also **Retryable**), **View** (opens
the run in the client), and the cancel, retry and rerun actions above. **Job States** shows the
**Attempt** and **Retryable** of each state.

## Required permissions

| Action                                             | Required                                                                  |
| -------------------------------------------------- | ------------------------------------------------------------------------- |
| List the runs of an asset (`GET /workflows?asset=`) | `EDIT` on every asset filtered on                                         |
| List every run (`GET /workflows` unfiltered)        | admin (`ROLE_ADMIN`: role `admin` or `databox-admin`); others get nothing |
| Read a run, follow its channel                      | `EDIT` on its asset, or admin                                             |
| Rerun a job, cancel a run                           | `EDIT` on its asset, or admin                                             |
| Retry the retryable failures of a workspace         | `EDIT` on the workspace                                                   |
| Run the ingest again (`trigger-workflow`)           | `EDIT` on the asset                                                       |

A run without asset (`Upload`) is only readable by admins (`App\Security\Voter\WorkflowStateVoter`).
The Workflow tab and the progress card are only shown to the editors of the asset (`edit`
capability).

## Console commands

```bash
# Assign the source file of an asset again: resets its analysis and duplicate links, then runs its ingest
dc run --rm databox-api-php su app -c "bin/console app:workflow:trigger-asset-ingest <assetId>"

# Run the ingest of every asset of workspaces (IDs or slugs; all by default), source left as it is
dc run --rm databox-api-php su app -c "bin/console app:workspace:ingest-assets [workspaces...]"

# Re-trigger the file analyses left pending (rerun, retry or new ingest), hourly by the scheduler
dc run --rm databox-api-php su app -c "bin/console app:file:unblock-analyses --dry-run"

# Print the stages and jobs of a run with their states
dc run --rm databox-api-php su app -c "bin/console alchemy:workflow:dump-workflow <workflowId>"
```

`app:workspace:ingest-assets` reports the assets ingested, skipped (no source) and in error;
`app:file:unblock-analyses` takes `--older-than` (seconds, `3600` by default), `--limit` and
`--dry-run` (see [Periodic tasks](../01_setup.md#periodic-tasks)). The library also registers
`alchemy:workflow:run <name>`, which starts a workflow without event: the shipped definitions
need the inputs of their event and are not meant to be started this way.

## Configuration

- `alchemy_workflow` (`databox/api/config/packages/alchemy_workflow.yaml`): the run entity
  (`doctrine.workflow_state_entity: App\Entity\Workflow\WorkflowState`), the Pusher channel
  prefix (`private-workflow-`; Pusher disabled in the test environment), `workflows_dirs`.
- The Messenger transports and the worker processes consuming them: [Databox workers](./workers.md).

## See also

- [Databox workers](./workers.md): transports of the jobs, priorities, bulk origin.
- [Integrations](./integration/01_integrations.md), [Renditions](./Renditions.mdx),
  [File analyzers](./FileAnalyzers.mdx), [Quarantine](./quarantine.md).
- [Operation tasks](./operation-tasks.md), [Automations](./automations.md),
  [Console commands](./console-commands.md), [Realtime](./realtime.md),
  [Asset lifecycle](./asset-lifecycle.md).
