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

## API

### `GET /assets` only returns the facets on demand

The databox API no longer computes the facets of a search by default: the
response of `GET /assets` only has its `facets` key with `facets=true`. Add
this parameter to the requests whose facets you read.
