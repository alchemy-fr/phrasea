# UPGRADE FROM 5.x to 6.0

## Upgrade checklist

1. Back up the PostgreSQL databases (databox, expose, uploader).
2. Apply the changes listed in the sections below.
3. Run `bin/migrate.sh`.

## Databox

- **Source import of the ingest workflows**: the `import_source` job is no longer part of the
  `asset-ingest` definition, only of the runs triggered with a source file to import. An ingest
  run still in progress during the upgrade whose source import has not ended cannot continue it:
  the job is shown as missing in the workflow view and cannot be rerun. Let the ingestions
  finish before upgrading, or trigger the ingest workflow of the affected assets again
  afterwards.
- **Content check of the source files**: the check is no longer a fixed job of the ingest
  workflow but the **Content Check** integration (`core.content_check`), added to every
  workspace, which an admin can now configure (`fixMimeType` option), disable or delete. Only
  the integrations that declare it in their `needs` wait for it: the existing workflow
  integrations and those of the new workspaces do, but **an integration you add to an existing
  workspace must declare Content Check in its needs**, otherwise it may process a file the check
  refuses. Disabling the Content Check integration disables the integrations needing it. An ingest
  run whose `check_content` job is queued but not done during the upgrade cannot go on: let the
  ingestions finish before upgrading, or trigger the ingest workflow of the affected assets again
  afterwards.
- **Workspace ingestion (`ingest_workspace_assets` operation task)**: the messages of the former
  implementation (`IngestWorkspaceAsset`) are no longer handled. Let the ingestion tasks in
  progress finish, or cancel them, before upgrading.
- **File names of the asset exports**: the rendition files of an export archive are now named
  `{title}-{rendition}.{ext}`, without the asset id, and suffixed `-2`, `-3`… when two of them
  have the same name. The naming can be set per workspace (`exportFileNameTemplate`, "Export file
  naming" in the workspace settings) and per export (`fileNameTemplate` of `POST /asset-exports`).
  To keep the former naming, set `{rendition}-{title}-{assetId}.{ext}` on the workspaces.
- **Uploader and Expose integrations**: saving an Uploader (`phrasea.uploader`) or Expose
  (`phrasea.expose`) integration now requires its base URL to answer as that application on
  `GET /_health/version` (`"app": "uploader"` or `"app": "expose"`). An Uploader or Expose 5.x does
  not answer it: upgrade it before modifying an integration that targets it.

## RabbitMQ

- **Consumer timeout policies**: the configurator now sets RabbitMQ policies named
  `phrasea-consumer-timeout*` (priorities 0 and 1) on the databox, expose and uploader vhosts, so
  that a long message is no longer redelivered after the 30 minutes of the server default (see
  [Delivery timeout](doc/tech/Databox/workers.md#delivery-timeout)). Only one policy applies to a
  queue, the one with the highest priority: if you set your own policies on these vhosts, add
  `consumer-timeout` to them. The timeouts are changed with `RABBITMQ_CONSUMER_TIMEOUTS`, to pass
  to the configurator (Helm chart included).

## Keycloak

- **Realm name**: the Phrasea realm is now displayed as "Phrasea Identity" instead of "Phrasea
  Auth" on the sign-in pages, from the next `bin/setup.sh` or `bin/migrate.sh`. A deployment that
  sets `KC_REALM_HTML_DISPLAY_NAME` itself (the Helm chart sets `htmlDisplayName` to "Phrasea
  Auth") must change its value to "Phrasea Identity" to keep both names consistent.

## Docker Compose

- **`dockerize` service removed**: the `dockerize` service (profile `dockerize`) is gone; the
  scripts of the repository wait for the services themselves. A deployment script that ran
  `docker compose run --rm dockerize` must wait otherwise, for instance by looping on
  `docker compose exec -T db pg_isready -h 127.0.0.1 -U "$POSTGRES_USER"`. The `dockerize`
  profile can be removed from `COMPOSE_PROFILES`.
