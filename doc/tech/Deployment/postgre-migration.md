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
   the dump into it (log in `tmp/export/postgre/<date>/restore.log`).

The former volume is left untouched. The script refuses to run when the new
volume already exists (`--force` deletes it first, after confirmation) or when
the former one is missing.

### Procedure

1. Stop the stack (volumes kept):

    ```bash
    docker compose down
    ```

2. Update the code and `.env`. A `POSTGRES_IMAGE` overridden in `.env.local`
   must point to a PostgreSQL 18 image, or be removed.
3. Copy the data into the new volume:

    ```bash
    bin/ops/db/migrate-postgre.sh
    ```

   The old major version is read from the volume; its image defaults to
   `postgres:<major>-alpine` (set `OLD_POSTGRES_IMAGE` to use another one).
4. Run the migrations, which also apply the roles and owners of the
   applications again:

    ```bash
    bin/migrate.sh
    ```

5. Start the stack and check the applications:

    ```bash
    docker compose up -d
    ```

6. Once everything is checked, remove the former volume (and the dump, which
   holds the password hashes of the roles):

    ```bash
    docker volume rm <project>_db
    rm -r tmp/export/postgre/<date>
    ```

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
