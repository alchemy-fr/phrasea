# UPGRADE FROM 5.x to 6.0

This document is not a change log. It is a checklist of steps to perform when upgrading from 5.x to 6.0.

## Upgrade checklist

1. Back up the PostgreSQL databases (databox, expose, uploader).
2. Apply the changes listed in the sections below.
3. Run `bin/migrate.sh`.

## Stack and deployment

### PostgreSQL 18

The applications now declare PostgreSQL 18 to Doctrine.

- **Bundled PostgreSQL (Docker Compose, `db` profile):** the `db` service runs
  PostgreSQL 18 on a new volume, `<project>_db_18`. Before starting the new
  stack, stop it (`docker compose down`, volumes kept) and copy the data of the
  former volume into the new one (every database and role):

    ```bash
    bin/ops/db/migrate-postgre.sh
    ```

    Then run `bin/migrate.sh`, start the stack and, once everything is checked,
    remove the former volume: `docker volume rm <project>_db`. A `POSTGRES_IMAGE`
    overridden in `.env.local` must be updated to a PostgreSQL 18 image, or
    removed. See [Upgrade PostgreSQL server version](doc/tech/Deployment/postgre-migration.md).

- **External PostgreSQL:** version 12 is the minimum, 18 is recommended.

### RabbitMQ 3.12

The configurator now sets a delivery timeout per queue through RabbitMQ
policies (`phrasea-consumer-timeout*` on the databox, expose and uploader
vhosts), which RabbitMQ only accepts from 3.12: `bin/migrate.sh` stops with
"RabbitMQ X is not supported" on an older server.

- **External or managed RabbitMQ:** upgrade it to 3.12 or later before running
  `bin/migrate.sh`.
- **Your own policies on these vhosts:** only the policy with the highest
  priority applies to a queue, and the configurator's have priorities 0 and 1.
  Add `consumer-timeout` to yours, otherwise the queues they match keep the 30
  minutes of the server default. See
  [Delivery timeout](doc/tech/Databox/workers.md#delivery-timeout).

### Server-Timing header of the APIs

The APIs no longer send the `Server-Timing` header by default, and their
`Slow request` log no longer holds the Elasticsearch timings. Set
`SERVER_TIMING_ENABLED=true` to get them back, and `SERVER_TIMING_DB_ENABLED=true`
as well to add the SQL queries (`db`, time and number). See
[API performance](doc/tech/Deployment/performance.md).

## Permissions

### Expose publications require the share permission on the assets

The basket synchronizations to Expose and the `expose_publish` automation action
now only publish the assets their user (the user who set up the synchronization,
the owner of the automation) may **share**, not only read. An asset this user
may only read is removed from the publication of a basket at its next
synchronization, and skipped by the next runs of an automation. Grant the "Share assets" permission (or the
`SHARE` bit on the assets) to these users where their publications must keep
these assets. See [Expose publication](doc/tech/Databox/baskets.md#expose-publication).

### "Use" and "Interact" permissions on integrations now apply

Since 5.0, the "Use" and "Interact" permissions granted on an integration had
no effect. `bin/migrate.sh` converts them and they now apply: the users and
groups they were granted to can read the data of the integration ("Use") or run
it ("Interact"). Check these grants after the upgrade. A public integration
remains usable by everyone, and "Interact" can now be granted on it as well.
