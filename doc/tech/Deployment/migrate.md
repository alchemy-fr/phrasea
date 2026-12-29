# Install and upgrade

Every image that owns persistent state (`configurator`, `databox-api-php`,
`expose-api-php`, `uploader-api-php`) exposes the same entry point, without any
argument:

```bash
bin/migrate.sh
```

It brings the state of the component to the version of its image: it installs
an empty database and upgrades an installed one. There is no separate install
and upgrade command, and nothing to tell the script: the orchestrators (the
root [`bin/setup.sh`](@phrasea-repo/bin/setup.sh) and
[`bin/migrate.sh`](@phrasea-repo/bin/migrate.sh) for Docker Compose, the Jobs of
the `alchemy-fr/phrasea-helm-charts` chart for Kubernetes) only decide **when**
it runs, as a one-shot container of the new image.

## Contract

- **When:** before the workloads of a new version start, at the installation
  and at every upgrade. The previous version may still be running: the
  migrations of a release stay compatible with the version it replaces.
- **Order between components:** the configurator first, then the APIs. The APIs
  are independent from each other and can run in parallel.
- **Preconditions:** the infrastructure is reachable (PostgreSQL, RabbitMQ, S3,
  Keycloak, and Elasticsearch for a Databox installation). The script waits for
  it by itself, within a time limit (`MIGRATE_WAIT_TIMEOUT`).
- **Exit code:** non-zero on failure, `64` with the usage when an argument is
  given. No partial state prevents running it again, except an installation
  killed during the schema creation itself (see [Known limits](#known-limits)).
- **Configuration:** environment variables only (see
  [Environment variables](#environment-variables)).

## State detection

Each component detects its own state with the `alchemy:migrate:state` command
(`alchemy/core-bundle`), which reads the connection and the table of its
Doctrine migrations configuration (`doctrine_migration_versions` for databox
and the configurator, `migration_versions` for expose and uploader):

- `installed` when the migrations table holds at least one row;
- `fresh` when no migration is recorded and the database has no other table
  than the migrations one;
- `partial` when no migration is recorded but other tables exist.

The script converges on that state, so it can always be run again safely:

- on a **fresh** database it installs (a new stack, or an app added to the stack
  by an upgrade);
- on a **partial** database it resumes an installation interrupted after the
  schema creation, once `doctrine:schema:validate --skip-mapping` confirmed
  that the schema matches the mapping; otherwise (a database restored without
  its migrations table, an older schema, the tables of another application) it
  fails without touching anything;
- on an **installed** database it migrates (an upgrade, a database restored
  before a new installation, or a second run that then changes nothing).

The script never drops anything: an installation creates the schema
(`doctrine:schema:create`, which fails rather than alter an existing table),
and the migrations are only marked as executed at the very end, so an
interrupted installation stays `partial` until the next run completes it. The
install path also resets the Databox index (`fos:elastica:reset`).

## Steps per component

### Common steps

The `bin/migrate.sh` of each image only runs `composer install` when
`vendor/` is missing (development), then sources the script shared by every
component,
[`lib/php/core-bundle/Resources/migrate/migrate.sh`](@phrasea-repo/lib/php/core-bundle/Resources/migrate/migrate.sh)
(shipped with `alchemy/core-bundle`, next to `alchemy:migrate:state`):

1. wait for PostgreSQL (`DATABASE_URL`, `CONFIGURATOR_DATABASE_URL` for the
   configurator, else `POSTGRES_HOST`/`POSTGRES_PORT`);
2. `doctrine:database:create --if-not-exists`;
3. the `prepare` step of the component;
4. `alchemy:migrate:state`, then:
    - `fresh`: `doctrine:schema:create`,
      `doctrine:migrations:sync-metadata-storage`, the `install` step of the
      component, `doctrine:migrations:version --add --all`;
    - `partial`: `doctrine:schema:validate --skip-mapping`, then the same steps
      as `fresh` without the schema creation, or a failure when the schema does
      not match the mapping;
    - `installed`: `doctrine:migrations:sync-metadata-storage`, the `upgrade`
      step of the component, `doctrine:migrations:migrate`.

### Steps of a component

A component adds its own steps by defining `migrate_prepare`,
`migrate_install` or `migrate_upgrade` in its `bin/migrate.sh`, before
sourcing the common script. They can use `CONSOLE` (the Symfony console), `log`
and `wait_for <description> <command...>`; a failing command fails the run.

| Component    | Step      | What it does                                                                                |
|--------------|-----------|---------------------------------------------------------------------------------------------|
| databox      | `prepare` | `app:database:configure` (idempotent PostgreSQL extensions)                                 |
| databox      | `install` | wait for Elasticsearch (`ELASTICSEARCH_URL`), `fos:elastica:reset`, `fos:elastica:populate` |
| configurator | `install` | `configure --install` with the `CONFIGURATOR_PRESETS`                                       |
| configurator | `upgrade` | `configure` with the `CONFIGURATOR_PRESETS`                                                 |

Expose and uploader have no step of their own. An upgrade does not need
Elasticsearch: the migrations are plain SQL, so databox only waits for it on an
install. `configure --install` builds the current state of every service, so the
Keycloak migrations are not replayed on a new installation: they are marked as
executed with the others.

`configure` provisions every enabled service (`CONFIGURATOR_CONFIGURE_<NAME>`):
databases, RabbitMQ vhosts and users, S3 buckets, Minio notifications, then the Keycloak
realm, roles, scopes and clients. It runs in both cases, so a resource added by
a new version is created on upgrade. Only `--install` creates the default admin
user (`DEFAULT_ADMIN_USERNAME`): on an upgrade, an admin deleted by the
operator is not created again with the default password.

## Docker Compose

There is no service dedicated to the migrations: the root
[`bin/setup.sh [preset...]`](@phrasea-repo/bin/setup.sh) and
[`bin/migrate.sh`](@phrasea-repo/bin/migrate.sh) run the `bin/migrate.sh` of
each image in a one-off container (`docker compose run --rm`) of its usual
service, `configurator` and `<app>-api-php`, so with the image the stack is
about to run, while the containers of the previous version keep running
(`run_migrate` in [`bin/functions.sh`](@phrasea-repo/bin/functions.sh)):

1. the `pre` phase of the [stack migrations](#stack-migrations-docker-compose)
   (`bin/setup.sh` on a new stack records them all without running them);
2. `docker compose up -d` of the infrastructure services of the active profiles
   (`traefik`, `minio`, `rabbitmq`, `db`, `redis`, `elasticsearch`): a service
   whose profile is not active (an external database, search engine or bucket)
   is left out. Keycloak is started too when `CONFIGURATOR_CONFIGURE_KEYCLOAK`
   is true;
3. what provisions the stack, one after the other: `elasticsearch-setup` with
   the `elasticsearch` profile, the configurator, `minio-setup` with the `minio`
   profile;
4. the migration of the APIs whose profile is active (`databox`, `expose`,
   `uploader`), in parallel, each line of their output prefixed by their
   service: an application left out of `COMPOSE_PROFILES` is neither migrated
   nor populated;
5. `docker compose up -d`, which replaces the containers;
6. the `post` phase of the stack migrations.

A failing `pre` stack migration or provisioning step stops the script; a failing
API lets the others finish, then stops it. Nothing is replaced in both cases:
fix the cause and run the script again. A failing `post` stack migration stops
it too, once the new version runs: run the script again to retry it. Ctrl+C stops and removes the containers of the migrations.

The two scripts only differ by their settings: until the migration of the APIs
included, `bin/setup.sh` replaces your `COMPOSE_PROFILES` by every infrastructure
and application profile, so that everything is provisioned, and it passes its
arguments, when it has any, to the configurator as `CONFIGURATOR_PRESETS`;
`bin/migrate.sh` keeps your `COMPOSE_PROFILES` all along. Both start the services
of your `COMPOSE_PROFILES` at the end, and pass `MIGRATE_WAIT_TIMEOUT` and
`CONFIGURATOR_PRESETS` to the containers when they are set.

Running `bin/migrate.sh` on an up-to-date stack migrates nothing (the CI checks
it right after `bin/setup.sh test`).

## Stack migrations (Docker Compose)

What changes the stack itself rather than the database of a component (moving
the data of a service to a new volume, a major upgrade of the bundled
PostgreSQL, a full reindex required by a release…) goes in a script of
[`bin/stack-migrations.d/`](@phrasea-repo/bin/stack-migrations.d), run once per
stack by the root `bin/setup.sh` and `bin/migrate.sh`
(`run_stack_migrations` in [`bin/functions.sh`](@phrasea-repo/bin/functions.sh)).

As in an `init.d` directory, the scripts run in the order of their names,
`<YYYYMMDD>-<name>.sh`, each called with the phase as its only argument:

- `bash <script> pre`: before anything else, while the previous version may
  still be running and before the infrastructure starts (a volume to copy before
  a service mounts it);
- `bash <script> post`: once the stack runs the new version, after
  `docker compose up -d` (a populate, a call to a running service).

A script ignores the phase it has nothing to do in. It runs from the root of
the repository, with the environment of `load-env` (`.env`, `.env.local`,
`COMPOSE_PROFILES`…), so it can call `docker compose` and source
`bin/functions.sh`. A non-zero exit code stops the script that runs it, and the
next run tries that phase again: in the `pre` phase, before any container is
replaced; in the `post` phase, the new version already runs.

The phases already run are recorded in `var/stack-migrations/<COMPOSE_PROJECT_NAME>`
(one `<name> <phase> <date>` line each, ignored by git), and never run again on
that stack. `bin/migrate.sh` runs those that are not recorded yet.
`bin/setup.sh` installs a new stack (no volume of the Compose project yet) at
the current version: it records both phases of every script without running
them, as `doctrine:migrations:version --add --all` does on an installation.
Run again on an installed stack, it upgrades it, and runs them as
`bin/migrate.sh` does: a `bin/setup.sh` used to upgrade a stack never skips a
migration it needs.

Since that file lives in the checkout, not in the stack, a script must still
check that it applies, and do nothing otherwise: a new checkout of an existing
stack, or a `bin/migrate.sh` run on a stack that `bin/setup.sh` did not
install, runs them all. Delete a line to run a phase again.

```bash
#!/bin/bash
# The former volume of the service is no longer used.
set -euo pipefail

case "$1" in
  post)
    docker volume rm -f "${COMPOSE_PROJECT_NAME}_former"
    ;;
esac
```

| Script                                   | Phase  | What it does                                                                                                                                                        |
|------------------------------------------|--------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `20261215-postgresql-18.sh`              | `pre`  | Stops the stack and copies the former PostgreSQL volume into the PostgreSQL 18 one ([details](./postgre-migration.md))                                              |
| `20261221-compose-scheduler-profiles.sh` | `post` | Adds the `<app>-scheduler` profile to the `COMPOSE_PROFILES` of `.env.local` for each application it lists, after a backup of the file, and starts these schedulers |
| `20261221-databox-populate.sh`           | `post` | Rebuilds every Databox index when they do not fit the version ([details](#reindex-of-databox))                                                                      |

### Reindex of Databox

A populate rebuilds the indexes from the database with the current code, and may
last for hours: an upgrade crossing several versions that each need a reindex
must run a single one. So **one script only populates**,
`<YYYYMMDD>-databox-populate.sh`, and no other stack migration may. When a
release needs a reindex, do not add a script:

1. rename that one to the date of the change: it runs once more on the stacks
   that already ran it under its former name;
2. replace its `REQUIRED_FIELDS` by fields of the new mapping
   (`fos_elastica.yaml`), by which it recognizes the indexes already populated by
   that release. For a reindex without any new field, give it another sign to
   check, otherwise it finds the indexes up to date.

The script rebuilds every index when the asset index is missing, empty (a new
Elasticsearch volume) or a plain index created by a worker before this phase (not
the alias of a populate), when another index is such a plain index (reset on its
own first), or when a required field is missing or has another type (guessed by
Elasticsearch from a document written by the new version). It
does nothing otherwise, for instance when you populated by hand after the
upgrade. When the indexes are only outdated, the searches keep using them until
the new ones are ready.

`bin/migrate.sh` waits for the end of the populate, while the new version
already runs: on a large instance, run it where a closed terminal does not stop
it (`tmux`, `screen`…). Interrupted, the populate starts over at the next run.

Kubernetes does not run them: the chart handles the same changes in its own
Jobs.

## Helm

The chart runs one Job per component, named `<component>-migrate`, with
`args: ["bin/migrate.sh"]`. The same Job serves both operations:

| Operation      | Helm hook      | configurator weight | apps weight |
|----------------|----------------|---------------------|-------------|
| `helm install` | `post-install` | 0                   | 1           |
| `helm upgrade` | `pre-upgrade`  | 0                   | 1           |
| `helm upgrade` | `post-upgrade` | 0                   | (not run)   |

On install it is a Helm `post-install` hook: a real Helm `pre-install` hook
runs before any resource of the release exists, so it cannot reach the
infrastructure the chart embeds (PostgreSQL, RabbitMQ, Minio, Keycloak,
Elasticsearch). The workloads therefore start before their database is
installed, and only answer once the Jobs are done. The weights stay above
`elasticsearch-setup` (-5), below the other install hooks
(`create-databox-target` at 10, fixtures at 15).

On upgrade a `pre-upgrade` hook still reads the ConfigMaps and Secrets of the
previous release: Helm only replaces them once those hooks are done. The
configurator therefore runs a second time as a `post-upgrade` hook, which pushes
the values changed by the upgrade (URLs, mailer, credentials...) to Keycloak,
RabbitMQ and the buckets. Docker Compose has no such delay: its one-shot
containers read the current environment.

The Jobs run on install when `stack.running` and `stack.runSetups` are true, on
upgrade when `stack.running` and `stack.runMigrations` are true. The
configurator presets (`configurator.presets`) reach the Job through
`CONFIGURATOR_PRESETS`.

## Environment variables

| Variable                             | Used by      | Default | Description                                                                                                  |
|--------------------------------------|--------------|---------|--------------------------------------------------------------------------------------------------------------|
| `MIGRATE_WAIT_TIMEOUT`             | all          | `300`   | Seconds the script waits for PostgreSQL (and Elasticsearch for a databox install) before failing.            |
| `CONFIGURATOR_PRESETS`               | configurator | (empty) | Space-separated presets of `configure` (`test`, `dev`).                                                      |
| `CONFIGURATOR_SERVICE_WAIT_TIMEOUT`  | configurator |         | Still applies to the waits of `configure` itself (RabbitMQ, S3, Minio, Keycloak).                            |
| `CONFIGURATOR_CONFIGURE_<NAME>`      | configurator | `false` | Enables a configurator (`DATABASE`, `KEYCLOAK`, `MINIO`, `RABBITMQ`, `S3`). The Keycloak migrations are skipped (and not recorded) while `CONFIGURATOR_CONFIGURE_KEYCLOAK` is not true. |

## Known limits

- **Keycloak start order with Compose:** Keycloak starts before the
  configurator created its database; it only recovers thanks to
  `restart: on-failure`.
- **Overwritten on every run:** the policy of the configurator bucket, the Minio
  notifications and the realm settings (as `synchronize` already did).
- **Retries and errors:** the configurator retries 4xx answers but not the S3
  or DBAL errors; `S3Manager` swallows every 409; bucket creation sends no
  `LocationConstraint`.
- **Hard-coded values:** the lists of apps and scopes duplicated in the Keycloak
  migrations, the `s3events` vhost, `server_version: '18'`.
- **Keycloak enabled after the installation:** the migrations are marked as
  executed on a fresh install even when `CONFIGURATOR_CONFIGURE_KEYCLOAK` is
  false. Enabling it later configures Keycloak through `configure`, but without
  `--install`, so the default admin user is not created.
- **Restore:** Elasticsearch is not repopulated when a restored database is
  detected as `installed`. Run `bin/console fos:elastica:populate` in
  `databox-api-php` yourself.
- **Interrupted schema creation:** `doctrine:schema:create` is not
  transactional. An installation killed while it runs leaves an incomplete
  schema, which the next run refuses as `partial`: drop the database (it holds
  no data yet) and run the script again.
- **Chart hooks not migrated:** `create-databox-target`, the fixtures, the
  indexer and `es-index-cleanup` keep their own Jobs.
- **Ops scripts derived from the chart** (`bin/ops/configurator-configure.sh`,
  `bin/ops/configurator-migrate.sh`, `bin/ops/run-k8s-configurator-shell.sh`)
  point to chart templates or values that no longer exist.
- **Dead code:** `Migration20230807Command` (2.x to 3.0 migration) is left as is.
- **Miscellaneous:** the `CONFIG_IS_PUBLIC` logic of `get-config.sh` looks
  inverted, and nothing creates `/docker/worker-ready`.
