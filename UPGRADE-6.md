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

### Server-Timing header of the APIs

The APIs no longer send the `Server-Timing` header by default, and their
`Slow request` log no longer holds the Elasticsearch timings. Set
`SERVER_TIMING_ENABLED=true` to get them back, and `SERVER_TIMING_DB_ENABLED=true`
as well to add the SQL queries (`db`, time and number). See
[API performance](doc/tech/Deployment/performance.md).
