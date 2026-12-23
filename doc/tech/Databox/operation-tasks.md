---
title: 'Operation tasks'
---

# Operation tasks

Operation tasks are the maintenance operations an admin starts on a whole workspace or
attribute: reindexing, rerunning the ingest, importing the files referenced by URL,
rewriting attribute values. Each task is recorded with its payload, its status, its progress
and its output, and runs in the background on the `task` transport.

## Concepts

- A **task** is a row of `operation_task` (`App\Entity\Admin\OperationTask`): its type
  (`task`), its `payload`, its owner (`ownerId`, the user who started it: an admin, but for some
  internal tasks), its status, its dates (`createdAt`, `startedAt`, `endedAt`), its progress
  (`progress` out of `itemTotal`, `estimated`, `remaining`) and its `output` (text appended as it
  runs).
- A **task type** is a service implementing `App\OperationTask\OperationTaskInterface`
  (`getName()`, `validate(array $payload)`, `handle(array $payload, RunContext $context)`),
  registered under its name with `#[AsTaggedItem(index: self::NAME)]` and found by
  `App\OperationTask\OperationTaskRegistry`.
- `App\OperationTask\OperationTaskManager` creates the task (after `validate()`), dispatches
  a `RunOperationTask` message, then runs it in the worker.

## Task types

| Name (`task`)               | Client label                    | Payload                                                              | What it does                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| --------------------------- | ------------------------------- | -------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `index_assets`              | **Index assets**                | `workspaceId`, `assetId` (both optional)                             | Indexes the assets in Elasticsearch, in the task itself, with a progress over the assets: all of them, those of the workspace, or the one asset (`App\Elasticsearch\AssetIndexer::index()`). It then removes from the `asset` index the documents of the same scope whose asset no longer exists in the database (`App\Elasticsearch\AssetIndexOrphanCleaner`).                                                                                                                                         |
| `ingest_workspace_assets`   | **Ingest workspace assets**     | `workspaceId` (required), `concurrency` (1 to 100, default 10)       | Starts the ingest workflows of the assets of the workspace created before the task started, on behalf of the owner of the task, `concurrency` assets at a time: an `IngestNextWorkspaceAsset` message (on `bulk`) starts the next asset when the workflows of a previous one end, whatever their outcome. The progress counts the assets whose workflows have ended; the task completes when the last ones end (`App\Service\Asset\WorkspaceAssetIngester`, `App\OperationTask\WorkspaceIngestDriver`). |
| `import_files`              | **Import files**                | `workspaceId` (required)                                             | Dispatches one `ImportFile` message (on `heavy`) per file of the workspace stored as a URL (`storage` = `url`), to fetch it and store it on the main storage. The task completes once the messages are dispatched: the imports go on after it.                                                                                                                                                                                                                                                          |
| `store_fallback_attributes` | **Store fallback as attribute** | `definitionId` (required)                                            | For every asset of the workspace of the attribute definition (if it is enabled and has a fallback), stores the value its fallback resolves to as a real attribute value (origin `fallback_persisted`), for each locale of the fallback, where no value exists yet.                                                                                                                                                                                                                                      |
| `recompute_initial_values`  | **Recompute initial values**    | `definitionId` (required)                                            | For every asset of the workspace of the definition, deletes the values of that attribute and computes them again from its initial values and metadata reading (one transaction per asset).                                                                                                                                                                                                                                                                                                              |
| `switch_attribute_locales`  | **Switch attribute locales**    | `definitionId`, `fromLocale`, `toLocale` (required); `_` = no locale | Moves the values of the attribute from one locale to another in one SQL update (`_` matches, or sets, the values without locale), and writes the number of rows changed to the output.                                                                                                                                                                                                                                                                                                                  |
| `copy_attribute_values`     | **Copy attribute values**       | `sourceDefinitionId`, `targetDefinitionId` (required)                | Copies the values and the suggestions of an attribute to another one of the same workspace, type, entity list and `multiple` / `translatable` options (the task fails otherwise), by batches of assets reindexed as they are copied. An asset having a value or a suggestion on the target already is skipped, so the task can be run again. The output gives the number of values copied, and of assets filled and skipped (`App\Service\Asset\Attribute\AttributeValuesCopier`).                      |
| `revalidate_attribute_values` | **Check attribute values**    | `definitionId` (required)                                            | Checks every stored value of the attribute (suggestions included) against its type and its [limits](./Attributes.mdx#limits-of-the-values), by batches of assets: the values out of them are flagged as invalid, those back within them no longer are. Only the values whose flag changes are written, and only their assets are indexed again. The output gives the number of values checked, flagged and restored, and the number of filled assets whose number of values is out of bounds with the first 20 of them (`App\Service\Asset\Attribute\AttributeValuesRevalidator`). |

A missing required key answers **400** (`workspaceId is required`,
`definitionId is required`…), as do an invalid `concurrency` (`concurrency must be between 1 and
100`) and a copy from a definition to itself; an unknown task name is refused (`Task "{name}" not
found`).

`copy_attribute_values` is not in the catalog of the client: it is started by the duplication of an
attribute with its values (see [Duplicating a definition](./Attributes.mdx#duplicating-a-definition)),
on behalf of the user who duplicates it, or through the API.

`revalidate_attribute_values` is also started by `POST /attribute-definitions/{id}/revalidate-values`,
offered when the limits of an attribute are saved (see
[Existing values](./Attributes.mdx#existing-values)), on behalf of the user who saves them.

`store_fallback_attributes` and `recompute_initial_values` share
`App\Service\Asset\Attribute\AttributeDefinitionOperationRunner`, which walks the assets one by one and updates the progress after each.

:::warning
`switch_attribute_locales` is a bulk update of the attribute rows: Doctrine listeners do not
run on it, so the assets are not reindexed by the task itself. Run **Index assets** on the
workspace afterwards.
:::

## Lifecycle

| Status        | Value | Set when                                                                       |
| ------------- | ----- | ------------------------------------------------------------------------------ |
| `Pending`     | `0`   | the task is created and its `RunOperationTask` message dispatched              |
| `In Progress` | `1`   | a worker picks it up (atomic move from `Pending`, which also sets `startedAt`) |
| `Completed`   | `2`   | `handle()` returned, or, for a fanned-out task, the last item was processed    |
| `Failed`      | `3`   | `handle()` threw: the error message is appended to the output                  |
| `Cancelled`   | `4`   | an admin cancelled it while it was `Pending` or `In Progress`                  |

`Completed`, `Failed` and `Cancelled` set `endedAt`.

- A task cancelled (or deleted) before a worker picks it up is never run.
- A task that fans out its work (`ingest_workspace_assets`) defers its completion
  (`RunContext::deferCompletion()`): it stays `In Progress` once its handler returns, and the
  end of the workflows that brings `progress` to `itemTotal` completes it
  (`App\OperationTask\OperationTaskProgress::finalizeIfComplete()`, exactly once even with
  several workers). A workspace without assets completes right away.
- The ingestion records each asset it starts in `operation_task_item` (claimed in id order
  under a lock of the task, done when its workflows end), and marks the workflows it starts
  with its id (`operationTaskId` in their context). The end of the last workflow of an asset
  (`App\Listener\WorkspaceIngestWorkflowListener`) counts it once, even when an event is
  replayed or a job re-run, and dispatches the `IngestNextWorkspaceAsset` that starts the next
  one. An asset deleted before its turn is left out of the total.
- A failure on one asset of an ingestion (a workflow that fails, or cannot be started) is only
  logged: the asset still counts as processed, so that the task completes.
- A workflow that never ends (a lost job) keeps its place among the assets in progress, and the
  task never completes: cancel the workflow (`POST /workflows/{id}/cancel`, see
  [Workflows](./workflows.md)) to release its place.

### Progress

A task calling `RunContext::start($total)`, `advance()` and `finish()` updates `progress`,
`itemTotal`, `estimated`, `remaining` and its output in the database at each step. The API
also returns `progression` (percentage, null while the total is unknown). The fanned-out
ingestion counts its assets with atomic SQL increments instead, when their workflows end.

Each change is signaled, once written in the database, on the `private-task-{id}` channel
(admins only, see [Realtime updates](./realtime.md)) by `App\OperationTask\OperationTaskPusher`:

- `status`, with the new `status`, whenever the task starts, completes, fails or is cancelled;
  never when the row did not change (a task already cancelled or completed);
- `progress`, without payload, at each step of `RunContext`, at each asset counted, when the
  workflows of an asset of an ingestion start and when each of them ends (its **Workflows**
  counts change). At most one per second per task in a worker process: a task may advance
  thousands of times per second.

The events are hints: the details page reads the task again through the API, at once on a
`status` event and on its subscription, one second after a `progress` event (which also
covers the events dropped by the limit). It reads it again every 30 seconds as well in case
an event is missed, every 3 seconds when realtime is not configured, and not at all once the
task is over.

### Cancellation

`POST /operation-tasks/{id}/cancel` sets a `Pending` or `In Progress` task to `Cancelled`
(atomically: a task completing meanwhile is not turned into a cancelled one) and answers 409
otherwise. The task stops at its next step:

- a task reporting its progress reloads its row at each step and stops on a cancellation
  (`OperationTaskCancelledException`, logged, not an error); what it already did is kept;
- a cancelled ingestion starts no further asset, and its workflows still running are cancelled
  (see [Workflows](./workflows.md)); a workflow that cannot be cancelled is only logged;
- a task without steps (`switch_attribute_locales`, the dispatch of `import_files`) runs to its
  end, and its final state never overwrites the cancellation.

### Deletion

`DELETE /operation-tasks/{id}` removes a `Completed`, `Failed` or `Cancelled` task and its
output from the history; it answers 409 for a task still `Pending` or `In Progress` (cancel it
first). Tasks are kept until they are deleted.

## API

Every operation requires `ROLE_ADMIN` (the `admin` or `databox-admin` role).

| Method and path                     | Body / response                                                                                                                                                             |
| ----------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET /operation-tasks`              | The tasks, the last created first.                                                                                                                                          |
| `GET /operation-tasks/{id}`         | One task: `task`, `payload`, `status`, `output`, `createdAt`, `startedAt`, `endedAt`, `progress`, `itemTotal`, `progression`, `estimated`, `remaining`, `ownerId`, `owner`, and `workflowCounts` for a workspace ingestion. |
| `POST /operation-tasks`             | `{"task": "ingest_workspace_assets", "payload": {"workspaceId": "…", "concurrency": 5}}` (`task` required): creates and queues the task, answers it `Pending`.              |
| `POST /operation-tasks/{id}/cancel` | No body: the task, `Cancelled`; 409 unless `Pending` or `In Progress`.                                                                                                      |
| `DELETE /operation-tasks/{id}`      | 204; 409 unless `Completed`, `Failed` or `Cancelled`.                                                                                                                       |

`workflowCounts` counts the ingest runs started by an `ingest_workspace_assets` task, by
status: `{"started": 2, "success": 1250, "failure": 3, "cancelled": 0}` (every key present). It
is only in the responses of one task (`GET /operation-tasks/{id}`, the cancellation), never in
the list. The runs are those of `GET /workflows?operationTask={id}` (see
[Workflows](./workflows.md#api)).

## Client screen

**Operation tasks**, settings menu → **Operation tasks** (admins), one URL per view
(`features/operation-tasks/OperationTasksScreen.tsx`):

| Route                     | View                                                                                                                                                                                                                                                                                                     |
| ------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `/admin/tasks`            | The history: label, owner, creation date, duration, **remaining** time, status badge (**Pending**, **In progress**, **Completed**, **Failed**, **Cancelled**), a progress ring while in progress; **Refresh**, **New task**, **Load more**; **No task yet** when empty.                                  |
| `/admin/tasks/new`        | The catalog of the types an admin starts (all but `copy_attribute_values`) with their description.                                                                                                                                                                                                       |
| `/admin/tasks/new/[task]` | The form of a type: **Workspace**, then **Attribute** (picked in that workspace), **From locale** / **To locale** (**No locale** or the enabled locales of the workspace), **Assets processed at the same time** (ingestion, 10 when empty); **Run** starts it (**Task started**) and opens its details. |
| `/admin/tasks/[id]`       | The details: **Owner**, **Created at**, **Started at**, **Ended at**, **Duration**, **Items**, **Progression**, **Payload** (copiable), **Output**, and, for a workspace ingestion, **Workflows**: the counts of its runs by status, each opening the **Workflows** list on the runs of the task with that status (**See all the workflows** without status); **Cancel the task** while it is pending or in progress, **Delete the task** once it is over. Kept up to date by realtime until the task is over (see [Progress](#progress)). |

The form of **Index assets** only offers the workspace (optional); `assetId` is only reachable
through the API. The workspace of the attribute tasks is only used by the form, to pick the
attribute: the task works on the workspace of the attribute definition.

The administration (EasyAdmin) lists and shows the tasks under **Maintenance → Operation
Tasks** (filters on task, status, owner and dates), without creation nor edition.

## Transport

`RunOperationTask` goes to the `task` transport, consumed by its own worker process: a long
task never delays the interactive queues, and does not wait behind them either. The messages a
task dispatches keep their own transport (`IngestNextWorkspaceAsset` on `bulk`, `ImportFile` on
`heavy`), and the workflows a task starts run on the bulk transports. See
[Databox workers](./workers.md).

## Required permissions

Admins only (`ROLE_ADMIN`), for the API, the client screen and the administration. A task acts
with no user rights involved, on every asset of the workspace; the ingest workflows it starts
are initiated on behalf of its owner. The duplication of an attribute with its values, which starts
a `copy_attribute_values` task, only requires the `EDIT` right on the attribute definition, and so
does `POST /attribute-definitions/{id}/revalidate-values`, which starts a
`revalidate_attribute_values` task.

## See also

- [Workflows](./workflows.md): the ingest started by **Ingest workspace assets**.
- [Databox workers](./workers.md): the `task` and bulk transports.
- [Elasticsearch populate](./es_populate.md): the full reindexing of the instance.
- [Console commands](./console-commands.md), [Administration](./administration.md).
