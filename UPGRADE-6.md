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

## Databox API

### Stricter input validation

Values that the API used to store are now refused with a 422:

- **`privacy` of assets and collections** (`POST`/`PATCH` `/assets`, `/collections`): only
  the values 0 to 5 are accepted (see `privacyLabel` for their names). Fix the clients and
  scripts that send another value.
- **`actions` of asset policies** (`POST`/`PATCH` `/asset-policies`): each action must be an
  object with an `action` name, and a `hide_rendition` or `hide_attribute` action must carry
  its `definitionId`. Unknown actions are still kept and ignored.
