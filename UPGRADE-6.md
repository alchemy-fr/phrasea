# UPGRADE FROM 5.x to 6.0

## Upgrade checklist

1. Back up the PostgreSQL databases (databox, expose, uploader).
2. Apply the changes listed in the sections below.
3. Run `bin/migrate.sh`.

## Integrations

### Uploader and Expose: the base URL must be the API of that application

When an Uploader (`phrasea.uploader`) or Expose (`phrasea.expose`) integration is
saved, Databox calls `GET {baseUrl}/_health/version` and refuses the base URL
unless the answer names the expected application (`"app": "uploader"` or
`"app": "expose"`), e.g. the URL of the Databox API set in an Uploader integration.
A base URL that cannot be reached (network error or 5xx answer) is accepted
unchecked.

An Uploader or an Expose older than this version does not answer `app`: the
integrations targeting it can no longer be saved. Upgrade that Uploader or Expose
first. The integrations already saved keep working until they are modified.

## Databox

- **Workspace ingestion (`ingest_workspace_assets` operation task)**: the task no longer
  starts the ingest workflows of every asset of the workspace at once, but those of at most
  `concurrency` assets at a time (new optional payload key and form field, 1 to 100, default
  10). The next asset starts when the workflows of a previous one end, the progress counts the
  assets whose workflows have ended, and the task completes when its last workflow ends.
  Cancelling the task now also cancels its workflows still running. Let the ingestion tasks in
  progress finish, or cancel them, before upgrading: their pending `IngestWorkspaceAsset`
  messages are no longer handled.
