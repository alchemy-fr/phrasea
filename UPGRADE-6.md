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
  PostgreSQL 18 on a new volume, `<project>_db_18`. `bin/migrate.sh` copies the
  data of the former volume into the new one (every database and role), and
  **stops the stack** during the copy. Do not start the new version
  (`docker compose up`) before running it: an empty `<project>_db_18` would be
  created, and `bin/migrate.sh` would then refuse to copy. Once everything is
  checked, remove the former volume: `docker volume rm <project>_db`. A
  `POSTGRES_IMAGE` overridden in `.env.local` must be updated to a PostgreSQL 18
  image, or removed. See [Upgrade PostgreSQL server version](doc/tech/Deployment/postgre-migration.md).
- **External PostgreSQL:** version 12 is the minimum, 18 is recommended.

### RabbitMQ delivery timeouts

The configurator now sets a delivery timeout per queue through RabbitMQ
policies (`phrasea-consumer-timeout*` on the databox, expose and uploader
vhosts), which RabbitMQ only accepts from 3.12.

- **External or managed RabbitMQ older than 3.12:** no policy is set and the
  server default (30 minutes) applies to every queue. Upgrade it to 3.12 or
  later, or raise `consumer_timeout` in its `rabbitmq.conf`, otherwise a longer
  processing is interrupted and started again.
- **Your own policies on these vhosts:** only the policy with the highest
  priority applies to a queue, and the configurator's have priorities 0 and 1.
  Add `consumer-timeout` to yours, otherwise the queues they match keep the 30
  minutes of the server default. See
  [Delivery timeout](doc/tech/Databox/workers.md#delivery-timeout).
