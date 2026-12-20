---
title: 'Quarantine'
---

# Quarantine

An asset whose file is rejected by the analyses (a duplicate, an unexpected content…) is put
in **quarantine**: it is hidden from the users who do not review the quarantine, and is not
processed further until someone accepts it, merges it into an existing asset, or deletes it.

See also [File analyzers](./FileAnalyzers.mdx) and [access control](./access-control.md).

## Asset status

`App\Entity\Core\AssetStatusEnum`:

| Value | Case          | Client label  |
|-------|---------------|---------------|
| 0     | `Accepted`    | "Accepted"    |
| 1     | `Pending`     | "Pending"     |
| 2     | `Quarantined` | "Quarantined" |

A new asset gets the default status of its workspace (`assetDefaultStatus` in the workspace
configuration, "Default asset status" in the workspace form; `Accepted` when unset).

## File analysis

The analysis of a file is stored in `App\Entity\Core\FileAnalysis`: a status (`success`,
`failed`, `skipped`, `bypassed`), a message, the results of each analyzer (`name`, `output`,
`actions`) and a hash of the analyzer configuration, used to tell when a file needs a new
analysis. The API exposes it as `analysisState` (`App\Entity\Core\FileAnalysisStateEnum`:
`not_analyzed`, `not_applicable`, `passed`, `failed`, `skipped`, `bypassed`).

The workspace setting **"Requires file analysis"** (`fileAnalysisRequired`, default `false`)
keeps the files whose analysis is pending from being processed. When it is set at the
creation of a workspace, `App\Service\Workspace\WorkspaceCreator` also adds a File Analyzer
integration (analyzers `checksum` and `doc_unique_id`, quarantine on rejection, from
`databox/api/src/Service/Workspace/fileAnalyzers.yaml`), and makes the main renditions wait for it.

`App\Service\Asset\FileProcessingGuard` refuses to process (renditions, analyses, external
services) a file whose content was rejected, whose analysis failed, or whose analysis is
pending in a workspace requiring it, the base renditions aside. A bypassed file is processed
again. A workflow job refused this way fails with the reason as its error (see
[Refused jobs](./workflows.md#refused-jobs)).

## What quarantines an asset

- **The File Analyzer integration** (`core.file_analyzer`, job `analyze` of the
  `asset_ingest` workflow, `heavy` queue): when an analyzer rejects the file, the job fails
  and applies the actions on rejection (`actions_on_reject` of the integration and the
  actions of the analyzers, `FileAnalyzerAssetActionEnum`): `quarantine`, `move_to_trash`,
  or `delete` (removes the asset and its file, and wins over the others). An accepted file
  makes the asset `Accepted`. The analyzers are in
  `databox/api/src/Border/FileAnalyzer/Analyzer/` (see [File analyzers](./FileAnalyzers.mdx)).
- **The content check** of the ingest workflow, the
  [Content Check integration](./integration/01_integrations.md#content-check-integration-corecontent_check)
  (`App\Integration\Core\ContentCheck\ContentCheckAction`): a file whose detected type is
  refused is marked as rejected and its asset quarantined. A later check accepting the content
  brings the asset back to the default status.
- **A refused import** of the source file (`ImportSourceFileAction`).

### Duplicates

The duplicates found by an analyzer (the `checksum` analyzer, for instance) are stored as
`App\Entity\Core\FileDuplicate` rows (file, duplicate file, analyzer), maintained by
`App\Border\FileAnalyzer\FileDuplicateManager`. They are the source of truth: the analysis
results hold no file id.

When a duplicate disappears (deleted, trashed, its source replaced),
`App\File\FileAnalysisReevaluator` updates the analyses of the files it duplicated, and
releases their assets from quarantine when no error is left; when it is restored, the
analyses fail again and the accepted assets go back to quarantine.

Analyses stuck in progress are unblocked hourly by `app:file:unblock-analyses`.

## Notification

When an asset enters the quarantine, whatever put it there, its owner gets the
`asset:quarantined` [notification](./notifications.md): in the app right away, by email in a
digest per workspace. It links to the review screen opened on the asset
(`/quarantine?asset={id}`). `App\Doctrine\Listener\AssetQuarantineListener` detects the status
change and `NotifyAssetQuarantinedHandler` sends it, unless the asset left the quarantine or
was deleted in between. Nothing is sent while notifications are disabled (the
`X-Notification-Disabled` header of the request behind the change), nor to an owner id that
is not a user UUID. The quarantine managers are not notified.

## Rights

| Right (`AssetVoter`) | Granted to                                                                 |
|----------------------|----------------------------------------------------------------------------|
| `QUARANTINE`         | the asset owner, the workspace owner, `OWNER` on the asset, metadata `PERM_QUARANTINE` (3) on the asset, its collections or the workspace, `OWNER` on a collection or the workspace |
| `QUARANTINE_BYPASS`  | `QUARANTINE`, plus `OWNER` or metadata `PERM_QUARANTINE_BY_PASS` (4) on a collection or the workspace (or their creator) |

In the permission editors of the workspaces and collections, the metadata are labeled
"View quarantined" and "Bypass quarantine". Reading a non-accepted asset requires
`QUARANTINE`.

## Visibility

- Searches only return `Accepted` assets by default (`AssetSearch::createBaseFilterQueries()`).
- A search filtering on the status (`@assetStatus`) returns the quarantined and pending
  assets the user may review: their owner, and the users and groups of the `quarantineUsers`
  and `quarantineGroups` fields of the asset document, computed by
  `App\Elasticsearch\AssetPermissionComputer` from the `OWNER` ACEs and the
  `PERM_QUARANTINE` metadata. Anonymous visitors get nothing.
- Similar asset searches, [shares](./shares.md) and the Expose synchronization of
  [baskets](./baskets.md) never deliver quarantined or pending assets.

## Resolutions

| Resolution        | API                                                     | Right                          | Effect |
|-------------------|---------------------------------------------------------|--------------------------------|--------|
| Bypass            | `POST /assets/{id}/quarantine-bypass`                   | `QUARANTINE_BYPASS`            | The analysis becomes `bypassed` (results kept) and the asset `Accepted`. Logged as "Quarantine bypassed" in the [audit log](./audit-log.md). |
| New version       | `POST /assets/{id}/add-as-version` `{targetAssetId}`    | `QUARANTINE_BYPASS`, `EDIT` on the target | The file becomes the source of the target asset (same workspace), its previous source a [version](./asset-lifecycle.md#file-versions); the quarantined asset is deleted. |
| Move to trash     | `POST /assets/delete-multiple`                          | `DELETE`                       | See [asset lifecycle](./asset-lifecycle.md#trash). |
| Delete for good   | `POST /assets/delete-multiple` with `hardDelete`        | `DELETE`                       | No trash. |
| Rerun the analysis | `POST /assets/{id}/quarantine-rerun-analysis`          | `QUARANTINE`                   | Checks and analyzes the file again (see below); the asset stays quarantined until a job accepts the file. Logged as "Quarantine analysis rerun". |
| Accept the detected type | `POST /assets/{id}/quarantine-accept-detected-type` | `QUARANTINE`              | Only for a file refused by the content check whose detected type (`detectedType` of the file) differs from its declared `type`: the file gets the detected type, and its name and `extension` the first extension of this type (`photo.jpg` → `photo.png`; the storage path is kept), then the content check runs again. Logged as "Detected type accepted". |

Neither of the last two bypasses anything: the content check and the analyses decide again,
and take the asset out of quarantine when they accept its file
(`App\Service\Asset\QuarantineAnalysisRerunner`). The rerun picks the smallest trigger in
the latest ingest workflow of the asset:

1. the jobs of the enabled [Content Check](./integration/01_integrations.md#content-check-integration-corecontent_check)
   integrations, when the file was refused or the check did not succeed: once they succeed,
   the integrations waiting for them (analyses, renditions…) run;
2. otherwise the jobs of the File Analyzer integrations, forced to analyze the file again;
3. a new ingest when there is no workflow, or none of these jobs ran in it.

A refusal no enabled content check can review any more (integration removed or disabled since)
is lifted only for a user having `QUARANTINE_BYPASS`, and the analysis decides (with no analyzer
either, the asset gets the default status of its workspace); for the others, nothing is rerun
(`forbidden`, answered as a `400`). Nothing is rerun while one of these jobs is still running
(`analysis_in_progress`, answered as a `400`).

The file exposes `detectedType` and `contentRejected` along with its `analysis`.

`GET /assets/{id}/duplicates` lists the duplicates of an asset (`AssetDuplicatesProvider`).

### Batch resolution

Up to 100 assets per request, `App\Service\Asset\QuarantineResolver` checking each one again:

- `POST /assets/quarantine/prepare-batch` `{ids}` (`QuarantineBatchPrepareProcessor`) answers,
  per asset, which actions are possible (`bypass`, `trash`, `delete`, `mergeAsVersion`,
  `mergeDiscard`, `rerunAnalysis`), why the others are not (`reasons`), and its duplicates;
- `POST /assets/quarantine/batch` (`QuarantineBatchProcessor`) applies one action.

```json
{"action": "merge", "items": [{"id": "…", "targetId": "…"}], "addAsVersion": true}
```

`action` is `bypass`, `merge`, `trash`, `delete` or `rerun_analysis`. A merge with `addAsVersion` adds the file
as a version of `targetId` (optional when exactly one duplicate can receive it); without, it
deletes the incoming asset. The answer counts the `processed`, `skipped` and `failed` assets,
with a reason for each one left: `not_found`, `not_quarantined`, `forbidden`,
`no_duplicate`, `no_valid_target`, `no_source`, `target_required`, `invalid_target`,
`analysis_in_progress`, `error`. One asset
failing does not stop the others.

## Client

**Quarantine** in the collections panel opens the review screen `/quarantine`
(`?asset={id}` to open one asset; `features/assets/quarantine/QuarantineScreen.tsx`); its
icon applies the status filter to the search instead ("List quarantined assets in the
search"). The banner "This asset is quarantined" of a quarantined asset links to it.

- The queue lists the quarantined assets ("… assets to review", "Nothing in quarantine"),
  "Skip" passes to the next one, "Open in search" opens the queue in the search.
- The "Analysis report" shows the analysis message and, per analyzer, the level and the
  message of each result.
- "Possible duplicates" lists the duplicates.
- "Resolve" offers "Bypass", "Merge duplicates", "Move to trash", "Delete permanently" and
  "Rerun the analysis", plus "Accept the detected type (…)" for a file refused by the content
  check whose detected type differs. The analysis report shows "Declared type …, detected …"
  whenever the detected type differs from the declared one. After a rerun, the asset stays in
  the queue until the analysis accepts it (unless it left the quarantine at once).
- "Merge duplicates" picks the existing asset, then, attribute by attribute, the "Incoming
  file" or "Existing asset" value; then "Keep the incoming file as a new version of the
  existing asset" or "Discard the incoming file".
- Batch: "Select" / "Select all" (Shift+click selects a range), then the same actions on the
  selection (but accepting the detected type); a batch merge keeps the values of the existing assets ("The values of the
  existing assets are kept."). Deleting for good asks to type "Delete". While
  assets are selected, the actions of "Resolve" give way to a hint pointing to the batch bar.
