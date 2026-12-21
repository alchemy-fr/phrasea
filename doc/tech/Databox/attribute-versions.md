---
title: 'Attribute versions'
---

# Attribute versions

Databox keeps the history of the attribute values of the assets, to show who changed what and
to restore previous values, on one asset or on many at once (undo a batch edit gone wrong, put
back the values an asset had with an older file).

The history is stored in the `attribute_version` table (`App\Entity\Core\AttributeVersion`), one
row per changed attribute (asset, definition, locale) and per write. The
[audit log](./audit-log.md) only records which definitions of an asset changed
(`asset_attribute_changed`); the operation ID of the versions is the `correlationId` of these
entries.

## What is recorded

A version holds the delta of the change, not a copy of the whole attribute:

- `removed`: the values removed, with their metadata (`position`, `origin`, `originVendor`,
  `originVendorContext`, `originUserId`, `confidence`, `locked`, `annotations`);
- `added`: the values added;
- the definition, the locale, the actor (`actorType`, `userId`, `userName`, `clientId`), the date
  and the `operationId` (the correlation ID of the request or message: every version of a batch
  shares it);
- `sequence`: microseconds since the epoch, strictly increasing within a process, which orders
  the versions of an asset.

A long text replaced by another one (a single value replaced by a single value, both of at least
512 bytes, `AttributeVersionRecorder::TEXT_DIFF_MIN_LENGTH`) is stored as a
[diff-match-patch](https://github.com/google/diff-match-patch) patch going from the new text back
to the old one (`patch`), with the xxh128 hash of both texts (`baseHash`, `resultHash`): the removed
item then has a `null` value and `added` is empty. The patch is only kept when it is shorter than
the old text and gives it back exactly; otherwise the old text is stored in full.

Not versioned:

- the initial filling of an empty attribute, when every new value comes from the initial values
  or the fallbacks (origins `initial`, `fallback`, `fallback_persisted`);
- the changes of metadata only (position, confidence, origin… of a value that stays);
- the suggestions (`review_pending` and `declined` values); accepting one is versioned;
- the embeddings.

The versions are written in the same transaction as the values:

- by `App\Doctrine\Listener\AttributeVersionListener` (`onFlush`) for the writes of the
  UnitOfWork: the API (`/attributes`), the workers, the integrations, the review of the
  suggestions;
- by `App\Attribute\AttributeChangeAuditor` for the batch updates (`POST /assets/{id}/attributes`,
  `POST /attributes/batch-update`), which write through DQL: the values are read before and after
  the batch.

Other DQL/SQL writes are not versioned: the change of the translatable locales of a definition
(`SwitchAttributeLocalesTask`), the merge and deletion of values by `AttributeRepository`, and the
face annotations written by `FaceManager`. A text patch whose base no longer matches the current
value (changed outside of the history) makes the history of this attribute unusable before that
point ("unavailable" on restore).

The versions are deleted with their asset and their attribute definition (`ON DELETE CASCADE`).

## Workspace settings

| Setting (`/workspaces`)          | Default | Effect                                                                                                                                                                    |
| -------------------------------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `attributeHistoryEnabled`        | `true`  | Records the versions. Turning it off stops recording and deletes the existing versions asynchronously (`PurgeWorkspaceAttributeVersions`, `p2`); they are hidden at once. |
| `attributeHistoryRetentionDelay` | `0`     | Days the versions are kept (`0`: forever, at most `3650`).                                                                                                                |

They are set in the client under **Workspace > Edit**. `app:attribute-versions:purge`, run every
night by the `databox-scheduler`, deletes the versions older than the retention delay and those
of the workspaces whose history is off (see [Console commands](./console-commands.md)).

The asset capability `attributeHistory` (`capabilities` of `/assets`) is true when the user may
edit the attributes of the asset and its workspace keeps the history.

## API

### History of an asset

`GET /attribute-versions?assetId=…`: the versions of an asset, the last one first, 50 per page
(`limit`, at most 100; `page`), filtered by `definitionId`. It requires the edition of the
attributes of the asset (`EDIT_ATTRIBUTES`) and only lists the definitions the user can see
(attribute policy, asset policy filters). Each version gives `definitionName`, `multiple`,
`locale`, `removed` (origin as a label), `added`, the actor, `createdAt`, `operationId`,
`restorable` (the user may edit this definition) and, for a text patch, `textDiff`: the change as
parts `{op: "equal" | "removed" | "added", text}` (separate places of the text are separated by
an `equal` part `…`).

### Restore

`POST /attribute-versions/restore` takes exactly one of three modes:

| Mode                     | Restores                                                                                                                    |
| ------------------------ | --------------------------------------------------------------------------------------------------------------------------- |
| `versionIds`             | the values before these versions (at most 10 000)                                                                           |
| `operationId` (`cursor`) | the values before an operation, on at most 10 000 assets per call: call again with `cursor` set to the `next` of the answer |
| `date`, `assets`         | the values the assets had at this date (ISO 8601), optionally of some definitions only (`definitionIds`)                    |

Options: `dryRun` (compute the result without writing anything) and `overwrite`.

The target state of each attribute is rebuilt by replaying its versions backwards from its
current values. When undoing versions (first two modes), an attribute changed since by another
version, or whose values no longer match what the version wrote, is a conflict: it is left
out, unless `overwrite` is given (the later changes are then undone as well).

The answer counts attributes (asset, definition, locale):

```json
{
    "assets": 12,
    "changes": 30,
    "conflicts": 2,
    "notEditable": 1,
    "unchanged": 4,
    "unavailable": 0,
    "next": null,
    "truncated": false
}
```

- `assets`, `changes`: the assets and attributes restored (or to restore, with `dryRun`);
- `conflicts`: the attributes changed since (restored only with `overwrite`, and still counted);
- `notEditable`: the attributes the user may not see or edit;
- `unchanged`: the attributes already in the target state;
- `unavailable`: the attributes whose history is broken by a change made outside of it;
- `next`: the cursor of the next assets of an operation, `null` when done;
- `truncated`: the date is older than the retention delay of a workspace: the older changes are
  no longer known.

It requires the edition of the attributes of every asset (`403` in the date mode; the other
modes skip the assets the user may not edit, `404` when none of the given versions remains) and
of each restored definition. The restoration is written as a batch update: it is logged and
versioned in turn, and can be undone the same way.

## Client

- Asset panel → **Attribute history** (when `attributeHistory`): the versions with their values
  and the text diffs, grouped by write; "Undo" undoes a change, "Undo all" every change of a
  write on this asset (a preview comes first). Undoing an operation on all its assets
  (`operationId`) is only offered by the API.
- Bulk action **Restore attributes** on a selection: a date (and time), "Preview changes" (a
  `dryRun`), "Also overwrite values changed since" when there are conflicts, then "Restore
  attributes". Large selections are sent in successive calls.
- Asset panel → **Versions** → "Save as…" → "Replace source file of this asset": "Also restore the
  attributes as they were with this file" restores the attributes at the date of the file version
  once the file is replaced.
- Workspace → **Edit**: the two settings above.
