---
title: 'Performance dataset'
---

# Performance dataset

`app:perf-dataset:generate` writes a SQL dump of a whole workspace holding the number of
assets given as argument, from a few hundred to hundreds of millions. It is meant to measure
the search and the application under load: the [fixtures](./fixtures.md) stay the dataset to
look at, this one is the dataset to weigh.

Only the database is generated: no file is written to the storage. The assets still have
their `File` rows, with a path, a size, a checksum and, for a share of them, the metadata an
ExifTool read would have stored.

```bash
dc run --rm databox-api-php su app -c "bin/console app:perf-dataset:generate 1000000"
```

The command:

1. creates the users and groups of the dataset in Keycloak (`perf-owner`, `perf-user-001`…,
   groups `perf-admins`, `perf-editors`…), or finds them when they already exist;
2. writes the dump in `var/perf-dataset/<assets>-<seed>/`, with `keycloak.sh`, which creates
   these users and groups in another Keycloak (see [Loading a dump](#loading-a-dump));
3. in the `dev` environment, offers to replace the database with the dump, then to index the
   assets in Elasticsearch. Both questions default to "no".

No ORM is involved: rows are written in the `COPY` text format, 250 000 assets per file.

## What is generated

One workspace, with everything the application can attach to it:

- **collections**: 12 root collections covering every privacy level, sub-collections down to
  6 levels, a branch in the trash; a few collections hold most of the assets, the others form
  a long tail. One asset out of 200 to 1000 (by preset) is a **story** with its own collection
  and 3 to 12 assets;
- **attribute definitions** (about 50) of every type (`text`, `textarea`, `html`, `code`,
  `json`, `web_vtt`, `keyword`, `color`, `id`, `privacy`, `boolean`, `number`, `duration`,
  `filesize`, `date`, `date_time`, `geo_point`, `ip`, `entity`), multi-valued, translatable
  (`en`, `fr`, `de`), faceted, sortable, suggested, restricted by a policy, limited to assets
  or to stories, disabled, not searchable, with a fallback, with initial values, read from the
  file metadata;
- **attribute values** from every origin (human, machine with its vendor and confidence,
  initial, stored fallback), locked or invalid ones, suggestions waiting for review,
  annotations, face embeddings, and the change history of some of them;
- **entity lists**: plain, with colors and translations, with emojis on some entities only,
  a 4-level hierarchy with placeholders and synonyms, an open list with pending and rejected
  entities and images, a big list (up to 50 000 entities), an empty one, a personal one, and
  the audits of some lists by two users;
- **renditions**: the definitions of a new workspace plus a locked and a disabled one, and
  1 to 4 renditions per asset, each with its file;
- **permissions**: 8 groups and 40 users, in several groups, one, or none. Access control
  entries on the workspace, on collections (group, user, everyone), on assets, on attribute and
  rendition policies and on every other kind of object; attribute filter rules; asset
  policies. `collection_access` is written as the application computes it;
- everything else: integrations with their needs, data and tokens, workspace variables and
  secrets, terms of use and signatures, templates, pages, display profiles, saved and recent
  searches, automations and their runs, shares, baskets, discussions, relationships,
  attachments, file versions, duplicates, waveforms, embeddings, workflow states, audit and
  change logs, imports, exports, operation tasks, remote inbox files, notifications, webhooks.

Text values are drawn word by word from public domain books, in the language of the value: a
long description is never written twice, and the words follow a natural distribution, with a
small share of rare made-up words that keeps the dictionary of the index growing with the
volume.

Four tables are left empty, because they only hold the state of a running application:
`esindex_state`, `populate_pass`, `messenger_messages` and `cache_items`.

Nothing in a dataset is left for a periodic task to act on: automations are disabled or
without schedule, webhooks are inactive, the remote inbox is disabled, the trash retention
delay outlasts the dates of the dataset, and the current version of the terms of use is the
empty one, which asks nobody for a signature. The few pending notification digests are the
exception: `alchemy:notifier:digest:flush` sends them to the `@phrasea.local` addresses of
the generated users.

## Presets

The rows written for an asset follow a preset, picked from the number of assets unless
`--preset` says otherwise:

| Preset     | Default for      | Attribute values | Renditions | Files with metadata | Rows per asset | Dump (gzip) | Database |
| ---------- | ---------------- | ---------------- | ---------- | ------------------- | -------------- | ----------- | -------- |
| `rich`     | up to 1 million  | ~27              | 4          | 100 %               | ~38            | ~1.8 KB     | ~12 KB   |
| `standard` | up to 20 million | ~21              | 2          | 25 %                | ~28            | ~1.1 KB     | ~8.6 KB  |
| `lean`     | above            | ~8               | 1 (source) | 2 %                 | ~13            | ~0.7 KB     | ~4.4 KB  |

`--attribute-fill`, `--renditions` and `--metadata-ratio` override one dimension of the
preset. The tables that do not follow the number of assets (shares, baskets, discussions,
logs, tasks…) get a fixed number of rows, multiplied by `--cap-scale`.

Before writing anything, the command prints the estimated number of rows, the size of the
dump and the size of the database, and stops when the directory has not enough free space.

## Options

| Option                                | Default                            | Purpose                                                                                     |
| ------------------------------------- | ---------------------------------- | ------------------------------------------------------------------------------------------- |
| `--output-dir`                        | `var/perf-dataset/<assets>-<seed>` | Directory of the dump                                                                       |
| `--seed`                              | `1`                                | Same seed, same options, same end date: same dump                                           |
| `--end-date`                          | today                              | Date of the most recent asset; the assets spread over the 5 years before                    |
| `--preset`                            | by number of assets                | `rich`, `standard` or `lean`                                                                |
| `--attribute-fill`                    | `1`                                | Share of the attribute values of the preset to write, from 0 to 1                           |
| `--renditions`                        | by preset                          | Renditions per asset, source included (1 to 4)                                              |
| `--metadata-ratio`                    | by preset                          | Share of the source files having metadata, from 0 to 1                                      |
| `--cap-scale`                         | `1`                                | Multiplier of the tables that do not follow the number of assets                            |
| `--jobs`                              | `1`                                | Processes generating (and loading) the parts                                                |
| `--part-size`                         | `250000`                           | Assets per part, a multiple of 1000                                                         |
| `--gzip-level`                        | `1`                                | Compression of the files, `0` for plain SQL                                                 |
| `--resume`                            |                                    | Keeps the parts already written in the directory, with the options of the first run         |
| `--users`, `--groups`                 | `40`, `8`                          | Accounts created in Keycloak                                                                |
| `--user-prefix`                       | `perf-`                            | Prefix of their names                                                                       |
| `--user-password`                     | none                               | Password given to the users it creates (an existing account keeps its own); without it they cannot log in                              |
| `--no-keycloak`                       |                                    | No call to Keycloak: the owners and the subjects of the permissions get made-up identifiers |
| `--import`, `--populate`              |                                    | Answer "yes" to the two questions asked in `dev`                                            |

Each process writes about 7 500 assets per second in `rich`, 12 000 in `standard` and 20 000 in
`lean`: a million `rich` assets take 35 seconds with `--jobs=4`. `--jobs` is opt-in: a process
takes a whole core.

A dump is tied to the Keycloak realm it was generated for (owners and subjects of the
permissions are its user and group identifiers) and to the schema of the database: after a
migration that adds or renames a column, generate it again.

## Format of a dump

```
manifest.json               options, Keycloak identifiers, columns of each table, row counts
                            (none when --resume kept parts)
keycloak.sh                 creates the users and groups of the dump in a Keycloak realm
00-header.sql.gz            every row that references no asset
10-assets-000000.sql.gz …   one part per 250 000 assets
90-footer.sql.gz            tables hanging off assets with a fixed size, then ANALYZE
```

Data only: `COPY "table" (…) FROM stdin;` blocks in the order of the foreign keys, and a few
single-line statements. A file bearing its final name is complete (it is written as `.tmp`
first), which is what `--resume` relies on. The parts do not depend on each other.

Identifiers are valid UUIDs built from the table, the seed and the index of the asset: they
grow with the index, so the indexes of the big tables are filled by appending. Random UUIDs
would spread the rows of an asset all over the indexes: SQL timings measured on a dataset are
slightly better than on real data of the same size.

## Loading a dump

In `dev`, the command replaces the content of the database itself, through the connection of
the application:

```bash
dc run --rm databox-api-php su app -c "bin/console app:perf-dataset:import var/perf-dataset/1000000-1"
```

| Option                         | Purpose                                                                                                         |
| ------------------------------ | --------------------------------------------------------------------------------------------------------------- |
| `--force`, `-f`                | No confirmation                                                                                                 |
| `--jobs`                       | Parts loaded at the same time                                                                                   |
| `--fast` / `--safe`            | Drop the secondary indexes of the big tables while loading, or keep them (default: fast above 2 million assets) |
| `--restore-indexes`            | Only recreate the indexes dropped by a fast import that was interrupted                                         |
| `--populate` / `--no-populate` | Index the assets in Elasticsearch afterwards, or not, without asking                                            |

The import checks that the dump is complete and that its columns are the ones of the
database, shows the target (host, database, number of workspaces and assets) and asks for a
confirmation. It then empties **every** table but `doctrine_migration_versions`, loads the
files with `COPY` and runs `VACUUM (ANALYZE)`. The schema is left as it is.

In fast mode, the definitions of the dropped indexes are written to `index-journal.sql` in the
directory of the dump before the first one is dropped, and replayed at the end. With a
superuser connection, the foreign key checks of the parts are skipped as well.

PostgreSQL sets the pace: a million `rich` assets (38 million rows) load in about 9 minutes
with `--jobs=4`, in either mode. Dropping the indexes only pays off once they outgrow the
memory of the server.

:::warning
`app:perf-dataset:import` and the import offered by `app:perf-dataset:generate` only run in the
`dev` environment: they wipe the whole database, every workspace included.
:::

Anywhere else, a dump is replayed with `psql` on a database whose schema is up to date
(`doctrine:migrations:migrate`) and whose tables are empty:

```bash
zcat var/perf-dataset/1000000-1/*.sql.gz | psql "$DATABASE_URL"
```

The search index is out of date after a load: run a [populate](./es_populate.md).

### Users and groups on another stack

The owners and the subjects of the permissions are Keycloak identifiers: on a stack whose
Keycloak is not the one the dump was generated with, its users and groups are created first,
with the same identifiers, by the `keycloak.sh` script written next to the dump. It needs
`curl` and `awk`, and runs from anywhere that reaches Keycloak:

```bash
KEYCLOAK_URL=https://keycloak.example.com \
KEYCLOAK_ADMIN=admin KEYCLOAK_ADMIN_PASSWORD=… \
PERF_USER_PASSWORD=… \
sh var/perf-dataset/1000000-1/keycloak.sh
```

| Variable                                       | Purpose                                                                                                                                  |
| ---------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `KEYCLOAK_URL`                                 | Base URL of Keycloak (required)                                                                                                          |
| `KEYCLOAK_REALM`                               | Realm of the application, `phrasea` by default                                                                                           |
| `KEYCLOAK_TOKEN`                               | An access token allowed to import into the realm                                                                                         |
| `KEYCLOAK_CLIENT_ID`, `KEYCLOAK_CLIENT_SECRET` | Or a client of the realm whose service account holds the `manage-realm` and `manage-users` roles of `realm-management`                   |
| `KEYCLOAK_ADMIN`, `KEYCLOAK_ADMIN_PASSWORD`    | Or an administrator of the `master` realm                                                                                                |
| `PERF_USER_PASSWORD`                           | Password of the users created; without it they cannot log in                                                                             |
| `IF_EXISTS`                                    | `SKIP` (default) keeps an account of the same name as it is; `OVERWRITE` deletes it and creates it again with the identifier of the dump |
| `CURL_OPTIONS`                                 | Extra options of `curl`, e.g. `--insecure`                                                                                               |

The script sends the accounts in one partial import of the realm, the only call of the admin
API that keeps the identifiers it is given, then checks that each one exists. An account of
the same name holding another identifier (one created by another dump, for instance) makes it
fail: run it again with `IF_EXISTS=OVERWRITE`. Running it again otherwise changes nothing.

The script is written with `--no-keycloak` as well: it then creates the made-up accounts of
the dump, which become real ones. No password is ever written to the dump directory.

## Limits

- **The populate is the real ceiling.** It reads the database page by page with an offset:
  1 h 40 for a million `rich` assets on a development machine, about a day for ten millions,
  out of reach for a hundred millions.
- **300 million assets do not fit on a development machine**: about 1.3 TB of database in
  `lean`, 3.7 TB in `rich`. Such a dump is generated with `--jobs` on a machine with enough
  cores and disk, and replayed with `psql`.
- The dataset holds one workspace. Its users see different parts of it, from everything
  (`perf-owner`, the members of `perf-admins`) to nothing (the users in no group).
