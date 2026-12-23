---
title: 'Audit log'
---

# Audit log

The audit log records who did what in Databox: every write (content, configuration,
permissions, attributes) and every download: through an export, or through a download link of
the API (a rendition, a version of the source file, a file of a share). Admins read it in the
Databox client (**Audit log** in the settings menu of the top bar) or in the admin
(**Logs > Audit Log**).

It is stored in the `audit_log` table, one row per action.

## What is logged

| Action (`action`)                                         | Logged when                                                                                   | `data`                                                                               |
| --------------------------------------------------------- | --------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| `object_created`                                          | an auditable object is created                                                                | `values`: the fields set (secrets masked)                                            |
| `object_updated`                                          | fields of an auditable object change                                                          | `changes`: `{field: [old, new]}`, `{field: {added, removed}}` for a list; `sort` for a reordering |
| `object_deleted`                                          | an object is deleted for good                                                                 | `purged`: objects deleted with it, by type; `reason`: `trash_retention` when the trash is emptied |
| `object_trashed` / `object_restored`                      | an asset, a collection or a workspace goes to the trash / comes back                          |                                                                                      |
| `asset_moved`                                             | the reference collection of an asset changes                                                  | `oldCollectionId`, `newCollectionId`                                                 |
| `asset_substituted`                                       | the source file of an asset changes                                                           | `oldSourceId`, `newSourceId`, `keepVersion`                                          |
| `asset_added_to_collection` / `asset_removed_from_collection` | an asset is linked to / unlinked from a collection                                        | `collectionId`, `collectionTitle`                                                    |
| `asset_attribute_changed`                                 | attributes of an asset change (one entry per asset and per batch)                             | `changes`: `[{definitionId, definitionName, locale, op}]`, see [Attribute versions](./attribute-versions.md) |
| `asset_quarantine_bypassed`                               | a quarantined asset is accepted despite its file analysis                                     |                                                                                      |
| `asset_quarantine_analysis_rerun`                         | the content check or the analysis of a quarantined asset is run again                         | `workflowId`, `jobIds` (the jobs rerun), or `ingestDispatched` (a new ingest)        |
| `asset_detected_type_accepted`                            | the source file of a quarantined asset gets the type detected from its content               | `from`, `to` (MIME types), `fileName` (before its extension changes)                 |
| `asset_copied`                                            | an asset is copied (the copy is logged as created)                                            | `destinationWorkspaceId`, `destinationCollectionId`, `options`                       |
| `asset_downloaded`                                        | an asset is exported (`POST /asset-exports`), or one of its files is downloaded through a [download link](#download-links) | export: `exportId`, `renditions`, `basketIds`; link: `renditions` (one definition id), or `renditionNames` (a rendition without definition), or `fileVersion` (`id`, `name`), plus `shareId` from a share |
| `rendition_deleted`                                       | a rendition of an asset is deleted                                                            | `renditionId`, `definitionId`, `definitionName`                                      |
| `collection_moved`                                        | the parent of a collection changes                                                            | `oldParentId`, `newParentId`                                                         |
| `basket_assets_added` / `basket_assets_removed`           | assets are put in / taken out of a basket (one entry per basket and per request)              | `assetIds`                                                                           |
| `basket_archived` / `basket_unarchived`                   | a basket is archived / unarchived                                                             |                                                                                      |
| `profile_updated`                                         | the items of a profile change                                                                 | `items`: `[{op, itemId, definitionId, key}]`                                         |
| `permission_granted` / `permission_changed` / `permission_revoked` | an access control entry is created / updated / deleted                               | `userType`, `userId`, `previousPermissions`, `permissions` (bit names and masks)    |
| `workflow_triggered`, `workflow_job_rerun`, `workflow_cancelled` | a workflow is triggered on an asset, a job is rerun, a run is cancelled                 | `workflowId`, `jobId`                                                                |
| `workflow_retryable_jobs_retry`                           | the retryable failed jobs of the runs are retried in bulk: on the workspace, or without object from the administration (every workspace) | `count` (the jobs to retry)                                                          |
| `automation_triggered`                                    | an automation is run on demand                                                                | `runId`, `dryRun`                                                                    |
| `workspace_terms_signed`                                  | a user accepts the Terms & Conditions of a workspace                                          | `termsVersionId`, `version`                                                          |
| `share_password_failed`                                   | a wrong password is given for a [share](./shares.md#password) (not once the attempts are limited) | `remainingAttempts`                                                              |
| `attribute_suggestion_accepted` / `attribute_suggestion_declined` | suggestions of an asset are accepted / declined (see [Attributes](./Attributes.mdx#status-of-a-value)), one entry per asset and per request | `suggestions`: `[{attributeId, definitionId, definitionName, locale, value, originVendor, originVendorContext}]`, plus `replaced` (the values replaced) when accepted |

The auditable objects are the entities implementing `App\Audit\AuditableInterface`:
assets, collections, workspaces, baskets, shares, saved searches and their automations,
profiles, pages, templates, attribute definitions, policies and filter rules, entity lists
and entities, rendition definitions and policies, workspace environment variables,
integrations and secrets. Their object type is the key of the `alchemy_track` entities map
(`config/packages/alchemy_track.yaml`), exposed by the API as the snake case short class
name (`asset`, `saved_search`...).

Not logged: reads (only the exports and the [download links](#download-links) are, not a file
displayed or opened by its display URL), the progress of imports and tasks, the workflow states,
the ACEs deleted with their object.

### Download links

A file is displayed by its `url` (signed URL of the storage, or of the CDN), which the API cannot
see being followed. To download it, the API gives a link of its own, `downloadUrl`, which logs
`asset_downloaded` and redirects to the file, served as an attachment named
`{asset name without extension} - {rendition or version name}.{extension}`:

| Link                                                    | Given by                                                                        |
| ------------------------------------------------------- | ------------------------------------------------------------------------------- |
| `GET /renditions/{id}/download?jwt=…`                   | `downloadUrl` of a rendition (`GET /renditions`, `GET /assets/{id}` and its attachments; not the lists of assets) |
| `GET /asset-file-versions/{id}/download?jwt=…`          | `downloadUrl` of a version of the source file (`GET /asset-file-versions`)      |
| `GET /s/{id}/a/{asset}/r/{rendition}/download?token=…` (`?jwt=…` for a share protected by a password) | `alternateUrls[].downloadUrl` of a [share](./shares.md#download) |

- `downloadUrl` is absent when the file is not served (not stored, not public, content rejected),
  as its `url`.
- The `jwt` of a rendition or of a version (`App\Security\FileDownloadTokenManager`) is signed
  for this file only and lasts as long as a signed URL of the storage (`S3_REQUEST_SIGNATURE_TTL`).
  It carries who was given the link (user and impersonator, or OAuth client): the link is followed
  by a browser without `Authorization` header, and the download is logged with that actor. Without
  a valid `jwt`, the link answers 403. Whoever is handed the link downloads the file in the name
  of the user it was given to, as with a signed URL of the storage.
- A link answers `302` to the file, or `{"url": "…"}` when the request asks for JSON first
  (`Accept: application/json`): a script fetches the file itself, a redirection to another
  origin being refused to it. The answer is never cached (`Cache-Control: no-store`).
- A `HEAD` request is not logged. One entry is logged per followed link, even if the transfer is
  then interrupted.
- The download of a share is logged with the visitor as actor: `anonymous` with their IP, or
  the user when the request carries their access token.

### How

- The `App\Doctrine\Listener\AuditLogListener` (onFlush, after the other listeners) logs
  what the UnitOfWork sees. A field with `#[App\Audit\AuditIgnore]` is left out of the
  diffs (`#[AuditIgnore(mask: true)]` logs `***` instead of its values, e.g. a workspace
  secret or a share token); the timestamps (`createdAt`, `updatedAt`...) and the `position`
  are always left out. An update without any remaining field is not logged.
- The writes the UnitOfWork does not see (DQL/SQL) are logged by their code: the attribute
  batches (`BatchAttributeManager`, through `AttributeChangeAuditor`, which compares the
  values before and after the batch), the collections trashed or restored, the sorts.
- The cascades (deletion of a workspace, a collection, assets) turn the log off with
  `AuditLogManager::mute()` and log a single `object_deleted` entry on their root, with
  the number of objects deleted with it.
- Elsewhere, `AuditLogManager::log()` only persists the entry: the caller flushes.

## Actor and asynchronous actions

Each entry has an `actorType`:

- `user`: `userId` and `userName` (the username at that time, kept even if the user is
  removed), and `impersonatorId` when an admin acts as the user;
- `oauth_client`: `clientId` (a client credentials token);
- `system`: a console command, the scheduler, a message dispatched without context, the
  endpoints called by external services (integration webhooks and callbacks, marked with the
  route default `AuditContext::SYSTEM_ROUTE_ATTRIBUTE`);
- `anonymous`: any other HTTP request without a signed-in user (e.g. a visitor of a share
  link), with its `ip`.

Most actions end in a Messenger handler (in a worker in production). The
`AuditContextMiddleware` stamps every dispatched message with the audit context of the
dispatching action (`AuditContextStamp`: actor, IP, URI, route, correlation ID), and
restores it while the message is handled: the trash, restoration, move or copy of an asset
is logged with the user who requested it. An automation acts as the owner of its saved
search (source `automation`).

The `correlationId` is generated once per HTTP request or console command and carried by
the messages it dispatches: it groups an action and its asynchronous effects (in the
client, a click on the `#…` of an entry filters on it). `meta` holds the `uri` and
`_route` of the original request and the `source` of the entry: `api`, `admin`,
`console` (with the `command`), `worker`, `automation` or `integration`. The secrets of the
`uri` are masked: the value of its `jwt`, `token` and `access` parameters is logged as `***`.

## Attribute values

`asset_attribute_changed` only names the changed definitions of the asset (with the locale and
the action), not their values: the values are kept by the
[attribute versions](./attribute-versions.md), whose `operationId` is the `correlationId` of the
entry. The history of the values follows the settings of each workspace (on by default, kept
forever unless a retention delay is set) and may hold personal or confidential data entered in
attributes.

## Retention

`app:audit-log:purge` deletes the entries older than `AUDIT_LOG_RETENTION_DAYS` days
(`DATABOX_AUDIT_LOG_RETENTION_DAYS` in `.env`, 365 by default, `0` keeps them forever).
The `databox-scheduler` runs it every night; `--days` overrides the delay.

## Audit of an asset

The **Audit** button of the asset view answers "where is this asset, who can see it, what
happened to it?". It is offered to the admins and to the users allowed to edit the
permissions of the asset (`editPermissions` capability), also for an asset in the trash or in
quarantine. The dialog has four tabs:

- **Distribution**: the [share links](./shares.md) holding the asset, the
  [baskets](./baskets.md) holding it, the Expose publications synchronized with these baskets,
  its collections and stories.
- **Access**: the effective privacy with what gives it, the additional conditions (access to the
  workspace, terms, attribute filter rules, trash, quarantine), every user and group with a right
  and where it comes from (ownership or access control entry, on the asset, a collection, a story
  or the workspace). **Test a user** tells what a given user may do on the asset, and why they
  cannot see it.
- **History**: the entries of the asset and of the shares holding it that the user may read, with
  a CSV export. The changes of the baskets are not included: they are logged on the basket.
- **Downloads**: the `asset_downloaded` entries of the asset, with the file downloaded (renditions,
  or version of the source file) and the share link it was downloaded through, if any.

What the user may not reach stays hidden: the link of a share they cannot read, the name of a
basket (only counted), collection or story they cannot read. The people with an access are always
named.

### What is not known

- The Expose publications are deduced from the synchronized baskets, Expose is not queried: those
  made by an automation, and those left online after a synchronization is stopped, are not listed.
  At most 50 refused assets are recorded per synchronization: beyond, the state of an asset not
  recorded is unknown.
- A file displayed or opened by its display URL (the players, "open in a new tab", a copied
  `url`, the permalink of a share without `/download`) is not logged: only the download links are.
- The files read by the desktop application are not logged, nor are the attached files downloaded
  from the page of a share.
- Past 300 downloads per hour for the same share and IP address (rate limiter
  `share_download_log`), the downloads of a share are served without being logged.
- The entries older than the [retention](#retention) are deleted.
- The members of the groups are not listed, nor are the admins, who access every asset.

### What only the admins see

In the entries served to a user who is not an admin (`AuditLogRedactor`), `ip` and `meta` are left
out, and `data` is limited to:

| Action                                                        | `data`                                                                                                                     |
| ------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| `asset_attribute_changed`                                     | the changes of the attributes the user may see, without the values the oldest entries hold                                  |
| `attribute_suggestion_accepted` / `_declined`                 | the suggestions of the attributes the user may see, without their value                                                    |
| `asset_moved`                                                 | the collections which still exist and which the user may read                                                              |
| `asset_added_to_collection` / `asset_removed_from_collection` | the collection, on the same condition                                                                                       |
| `asset_downloaded`                                            | `renditions`, `renditionNames`, `fileVersion`, `shareId`                                                                   |
| `permission_*`                                                | everything                                                                                                                 |
| `object_updated`                                              | the changed fields; their values only for `privacy`, `status`, `name`, `enabled`, `startsAt` and `expiresAt`, `{redacted: true}` for the others |
| any other                                                     | nothing                                                                                                                    |

An action whose `data` a user may see has to be added to `AuditLogRedactor`.

## API

`GET /audit-logs` (admins only, `ROLE_ADMIN`), the last entry first, 50 per page
(`limit`, at most 100; `page`). Filters:

| Parameter                     | Matches                                                  |
| ----------------------------- | -------------------------------------------------------- |
| `action[]`                    | action keys                                              |
| `actorType`                   | `user`, `oauth_client`, `system` or `anonymous`          |
| `objectType`, `objectId`      | the object                                               |
| `userId`                      | the acting user, or the admin impersonating them         |
| `clientId`                    | the OAuth client                                         |
| `workspaceId`                 | the workspace of the object                              |
| `correlationId`               | an action and its effects                                |
| `date[after]`, `date[before]` | ISO 8601 dates, inclusive                                |

`GET /audit-logs/{id}` returns one entry.

The [audit of an asset](#audit-of-an-asset) takes the right to edit its permissions:

| Endpoint                                 | Returns                                                                                                                                                      |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `GET /assets/{id}/audit`                 | `shares`, `baskets` and `hiddenBasketCount`, `publications`, `access` (`privacy`, `privacySource`, `conditions`, `grants`), `retentionDays` (0: unlimited)       |
| `GET /assets/{id}/audit-access?userId=…` | what this user may do (`permissions`), why they cannot view the asset (`denials`), `available: false` for a user who cannot sign in. Nothing is logged            |
| `GET /assets/{id}/audit-logs`            | the entries of the asset and of its readable shares, with the filters `action[]`, `actorType`, `userId`, `date[after]`, `date[before]`, `limit` and `page` |
| `GET /assets/{id}/audit-logs/export`     | the same entries as a CSV file, with the same filters, not paginated                                                                                         |

In the CSV file, a cell beginning with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed
with an apostrophe, so that a spreadsheet does not run it as a formula.

## Difference with the change log

The change log (`change_log` table, **Logs > Change Log** in the admin) records the raw changesets of a dozen configuration entities
(`LoggableChangeSetInterface` of the track bundle). The audit log covers those entities
too, with the actor, the workspace, the correlation and the semantic actions.
