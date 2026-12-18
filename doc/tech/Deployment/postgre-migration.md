# Upgrade PostgreSQL server version

The applications declare PostgreSQL 18 to Doctrine (`server_version: '18'`).
An external PostgreSQL must run version 12 at least; 18 is recommended.

## Bundled PostgreSQL (Docker Compose, `db` profile)

The `db` service runs the image of `POSTGRES_IMAGE` (`.env`). Since
PostgreSQL 18, the image keeps its data in `/var/lib/postgresql/18/docker`: the
service mounts a new volume, `<project>_db_18`, on `/var/lib/postgresql`. The
former volume, `<project>_db` (PostgreSQL 14 and older), is no longer mounted
and its data must be copied into the new one.

`bin/ops/db/migrate-postgre.sh` makes this copy:

1. it starts a temporary server of the former major version on `<project>_db`;
2. it dumps every database **and role** (with their passwords) with
   `pg_dumpall` of the new version, to `tmp/export/postgre/<date>/all.sql`;
3. it starts the `db` service, which creates `<project>_db_18`, and restores
   the dump into it (log in `tmp/export/postgre/<date>/restore.log`);
4. it writes the former major version to `PHRASEA_MIGRATED_FROM` at the root of
   the new volume.

The former volume is left untouched. When the copy fails once
`<project>_db_18` is created, the script removes that volume, so the next run
starts over (the dump and the restore log are kept). It refuses to run when the new
volume already exists (`--force` deletes it first, after confirmation), when
the former one is missing, or while a container of the stack other than `db`
runs (stop it first, or pass `--stop-stack`).

### Procedure

`bin/migrate.sh` (and `bin/setup.sh`) makes the copy on its own, through the
[stack migration](./migrate.md#stack-migrations-docker-compose)
`20261215-postgresql-18.sh`: when the `db` profile is active and
`<project>_db` exists, it runs `bin/ops/db/migrate-postgre.sh --stop-stack`,
which **stops the stack** (`docker compose stop`) for the duration of the copy,
once its checks pass. It does nothing
when the former volume does not exist, or when the new one already holds its
data (`PHRASEA_MIGRATED_FROM`). It fails when the new volume exists without
that file (the stack started on PostgreSQL 18 before the copy, with empty
databases): run `bin/ops/db/migrate-postgre.sh --force` with the stack stopped,
or remove the former volume if the data is already in the new one.

1. Update the code and `.env`. A `POSTGRES_IMAGE` overridden in `.env.local`
   must point to a PostgreSQL 18 image, or be removed. Do not start the stack
   (`docker compose up`) before the next step: it would create an empty
   `<project>_db_18`.
2. Run the migrations, which copy the data, then apply the roles and owners of
   the applications again, and start the stack:

    ```bash
    bin/migrate.sh
    ```

   The old major version is read from the volume; its image defaults to
   `postgres:<major>-alpine` (set `OLD_POSTGRES_IMAGE` to use another one).
3. Check the applications. Once everything is checked, remove the former volume
   (and the dump, which holds the password hashes of the roles):

    ```bash
    docker volume rm <project>_db
    rm -r tmp/export/postgre/<date>
    ```

To make the copy by hand instead, stop the stack (`docker compose down`, volumes
kept), run `bin/ops/db/migrate-postgre.sh`, then `bin/migrate.sh`, which then
finds the copy done.

### Rollback

While the former volume exists, go back to the previous PostgreSQL:

1. `docker compose down`;
2. set `POSTGRES_IMAGE` back to the previous image (e.g.
   `postgres:14.4-alpine`) in `.env.local`, and mount the former volume on the
   `db` service again (`db:/var/lib/postgresql/data`), for instance in a
   `docker-compose.override.yml` listed in `COMPOSE_FILE`;
3. `docker compose up -d`.

The data written to PostgreSQL 18 after the migration is not carried back.

## External PostgreSQL

`bin/ops/db/migrate-postgre.sh` does not apply: upgrade the server with the
tools of its provider (`pg_upgrade`, managed service upgrade…), then run
`bin/migrate.sh`.
