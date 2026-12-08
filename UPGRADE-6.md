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
