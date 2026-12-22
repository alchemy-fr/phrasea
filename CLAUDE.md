# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## ⚠️ Nothing is installed on the host — run everything through Docker

The host machine has **no PHP, no Composer, no Node/pnpm, no database, no Elasticsearch** installed. Do **not** run `php`, `composer`, `bin/console`, `phpunit`, `pnpm`, `vite`, etc. directly — they will fail or, worse, run against a non-existent environment.

Every command runs inside a Docker Compose service container. Use `dc` (see [Tooling](#tooling)) or `docker compose`:

```bash
dc run --rm databox-api-php su app -c "composer test"          # PHP / Symfony
dc run --rm databox-api-php su app -c "bin/console <cmd>"
dc run --rm dev pnpm install                        # JS / pnpm (via the `dev` container)
dc run --rm dev pnpm --filter databox-client build
```

The only things run from the host are the orchestration scripts in `bin/` (which themselves call `docker compose`) and git.

## What this is

Phrasea is an open-source Digital Asset Management (DAM) platform, built as a **monorepo of several independent applications** that share common PHP bundles and JS packages. Each application follows the same shape: a **Symfony API** (`*/api`) plus a **React client** (`*/client`).

The applications:

- **databox** — the core DAM (asset storage, collections, metadata, search, workflows). This is the main product; most work happens here.
- **expose** — public/shared asset publication.
- **uploader** — asset ingestion front-end.
- **dashboard** — client-only shell that ties the apps together (no API of its own).
- **configurator** — a standalone Symfony app that generates per-tenant configuration.
- **databox/indexer** — a Node.js service (not a client) for external indexing.

## Repository layout

- `databox/`, `expose/`, `uploader/` — each has `api/` (Symfony) and `client/` (Next.js).
- `dashboard/client/` — Next.js client only.
- `lib/php/*` — shared Symfony bundles (e.g. `core-bundle`, `auth-bundle`, `configurator-bundle`, `storage-bundle`, `es-bundle`, `notifier-bundle`, `report-bundle`, `workflow-bundle`, `rendition-factory`, `mcp-bundle`). Consumed by the API apps as Composer **`type: path` repositories, symlinked** — editing a bundle immediately affects the apps that depend on it.
- `lib/js/*` — shared React/TS packages published under the **`@alchemy/*`** scope (e.g. `@alchemy/core`, `@alchemy/auth`, `@alchemy/api`, `@alchemy/storage`). Consumed via pnpm `workspace:*`.
- `lib/js/core`, `lib/js/i18n`, `lib/js/theme`, `lib/js/ui` — the packages shared by the Next.js clients (every `*/client`), shipped as TypeScript sources (`transpilePackages`) and imported by subpath (`@alchemy/ui/ui/button`): `ui` (design system, modals, top bar menus, MIME types and file family icons, base stylesheet), `theme` (palettes, presets, organisation theme, theme menu), `i18n` (languages, i18next setup, translations common to every client — a client's own file overrides them key by key), `core` (OIDC client, stack/runtime config, Matomo, auth callback). Code needed by more than one Next.js client goes there rather than being copied; each package's stylesheet declares `@source '../src'` so that Tailwind sees its classes.
- `bin/` — orchestration scripts (setup, build, migrate, test); `bin/dev/` — developer helpers.
- `brand/` — the app logos as SVG, the single source of every favicon, manifest icon, Open Graph image and dashboard tile of the apps. Edit the SVG there, then run `bin/dev/deploy-brand.sh [logo…]` and commit the generated files (see `brand/README.md`); never edit those files in the apps directly.
- `infra/`, `docker-compose*.yml` — deployment and local stack.
- `doc/tech/` — the authoritative setup/dev docs (`01_setup.md`, `02_dev.md`, and per-app folders).

## Tooling

- **JS:** pnpm workspaces (`pnpm-workspace.yaml`) orchestrated by **Turbo** (`turbo.json`). Root scripts fan out across packages.
- **PHP:** each API is Symfony (PHP ^8.5) using **API Platform**, **Doctrine ORM**, **FOS Elastica / Elasticsearch**, and **Symfony Messenger over AMQP** for async work.
- **Everything runs in Docker Compose.** Nothing is installed on the host (see the warning at the top). PHP commands run inside the API containers (e.g. `databox-api-php`, `expose-api-php`, `uploader-api-php`); JS/pnpm commands run inside the `dev` container.

The docs recommend defining a `dc` shell function that wraps `docker compose` with the env files. `.env.local` is loaded before **and** after `.env`: Compose interpolates each file as it reads it, so a `PHRASEA_DOMAIN` set in `.env.local` must already be known when the derived URLs in `.env` are expanded (same order as `load-env` in `bin/functions.sh`):

```bash
function dc() {
    if [ -f .env.local ]; then
        docker compose --env-file=.env.local --env-file=.env --env-file=.env.local "$@"
    else
        docker compose "$@"
    fi
}
```

## Common commands

### First-time / stack setup

```bash
bin/build.sh              # build images in cache-optimal order
bin/setup.sh              # create databases + initial config
bin/migrate.sh            # run migrations against an already-deployed stack
bin/dev/reset-db-fixtures.sh  # WARNING: wipes DBs, loads fixtures, re-runs setup
dc up -d                  # start the whole stack
```

See `doc/tech/01_setup.md` and `doc/tech/02_dev.md` for the full dev bootstrap (mkcert, `/etc/hosts`, dev container).

### Frontend (pnpm/Turbo, run inside the `dev` container)

Prefix pnpm commands with `dc run --rm dev` (the clients normally run via `dc up`; use the `dev` container for one-off commands):

```bash
dc run --rm dev pnpm install
dc run --rm dev pnpm lint          # eslint across packages (Turbo)
dc run --rm dev pnpm lint:fix
dc run --rm dev pnpm format        # prettier
dc run --rm dev pnpm build         # builds across packages
```

Per-client: `pnpm --filter databox-client <script>` (scripts: `lint`, `build`, `cs` = lint:fix + format).

**Frontend tests use Vitest** (the clients, `databox/indexer`, `lib/js/api`, `lib/js/auth`, `lib/js/{core,i18n,theme,ui}`; `pnpm test` at the root runs them all through Turbo):

```bash
dc run --rm dev pnpm --filter databox-client test                      # vitest run
dc run --rm dev pnpm --filter databox-client test -- path/to/file.test.ts   # single file
dc run --rm dev pnpm --filter databox-client test -- -t "test name"         # single test by name
```

### Backend (Symfony, run inside the container)

Each API defines Composer scripts. `composer test` runs var-dump-check + PHPStan + PHPUnit.

```bash
dc run --rm databox-api-php su app -c "composer test"       # full check
dc run --rm databox-api-php su app -c "composer phpstan"     # static analysis only
dc run --rm databox-api-php su app -c "composer cs"          # php-cs-fixer
dc run --rm databox-api-php su app -c "composer phpunit"     # resets test DB + elastica, then PHPUnit
dc run --rm databox-api-php su app -c "composer phpunit:compact"   # same, agent-friendly output (PREFER THIS)
```

**Prefer `composer phpunit:compact`** (databox, expose, uploader): same run as
`composer phpunit` but with the `Alchemy\TestBundle\PHPUnit\CompactResultExtension`
PHPUnit extension — no per-test dot progress, full error/failure traces, and a
final one-line-per-defect recap, so even `| tail -50` shows the counts and every
failing test name. For a direct `bin/phpunit` call, add
`--extension 'Alchemy\TestBundle\PHPUnit\CompactResultExtension'`.

PHPUnit is 11.5: data providers are `public static` methods referenced with
`#[DataProvider('name')]` (no `@dataProvider` annotation), and abstract test base
classes are named `*TestCase` (PHPUnit warns about abstract `*Test` classes).

**PHPUnit needs 1G of memory.** The `composer phpunit` scripts already pass
`-d memory_limit=1024M`; when calling `bin/phpunit` directly, pass it yourself —
the databox suite peaks above 512M and dies with an "Allowed memory size
exhausted" fatal partway through.

**`cache:clear` also needs 1G of memory.** The Twig template warmup blows the
default 128M limit; run it as
`bin/console cache:clear` → `php -d memory_limit=1G bin/console cache:clear`
inside the API containers.

Single PHP test (PHPUnit filter):

```bash
dc run --rm -e APP_ENV=test databox-api-php su app -c "php -d memory_limit=1024M bin/phpunit --filter SomeTest tests/functional/Path/SomeTest.php"
```

Symfony console: `dc run --rm databox-api-php su app -c "bin/console <cmd>"`.

The API images run as root: a `bin/console` or `composer` without `su app` writes root-owned files into the bind-mounted `var/cache/dev` (HTMLPurifier, Twig…), which the `app` user then fails to remove (`cache:clear` → "Permission denied").

### Whole-repo / CI test flow

Tests are organised in three tiers, documented in `doc/tech/Development/ci.md`:

- `bin/test.sh quick` — static checks + unit tests, **no service needed**: `composer test:quick` per Symfony project (lint + PHPUnit `--testsuite unit`), `composer test` per PHP lib, `pnpm test:quick` (lint, typecheck, vitest). Runs on every push (`.github/workflows/quick.yaml`).
- `bin/test.sh standard` (default) — full `composer test` (unit + functional suites) inside the API images with db/redis/elasticsearch/minio up, plus the libs. Runs on PRs to main (`ci.yaml`) through `bin/dev/ci-tests.sh`, at the same time as `bin/dev/test-cypress.sh` (only the specs of the apps the change touches, see `bin/dev/cypress-scope.sh`; every spec on `release/**` and the release tier). On a push or a PR, the CI passes `--skip-quick`: Quick checks has already linted the commit and run its unit suites and PHP libs, so only `composer phpunit:functional` runs per API (no configurator, no libs); the release tier and `workflow_dispatch` keep the full run.
- `bin/test.sh release` — standard + `bin/dev/test-migrations.sh` (migrations replay + `schema:validate`) + `bin/dev/test-indexer-e2e.sh`. Runs on tags, nightly on main and on demand (`release.yaml`).
- `bin/dev/run-tests-in-ci-conditions.sh [tier]` — reproduces CI: builds, brings up the stack, runs the tier, then Cypress.

PHPUnit suites are directories: `tests/unit/` (plain `TestCase`, no service, namespace `App\Tests\Unit\`) and `tests/functional/` (kernel/stack, namespace `App\Tests\Functional\`).

- `bin/php-cs.sh` — php-cs-fixer across all Symfony projects and PHP libs.

The canonical project lists (used by the whole-repo scripts) live in `bin/vars.sh`: `SYMFONY_PROJECTS`, `CLIENT_PROJECTS`, `PHP_LIBS`, `JS_LIBS`.

## Architecture notes

- **API pattern:** Doctrine entities in `src/Entity`, exposed as API Platform resources; async processing via Messenger consumers (`src/Consumer`) reading from RabbitMQ; search backed by Elasticsearch through `es-bundle`/FOS Elastica. Files and renditions go through `storage-bundle` and `rendition-factory`.
- **Stack versions:** Symfony 8.1, API Platform 5, Doctrine ORM 3 / DBAL 4, PHPUnit 11.5. Doctrine mapping is attribute-only (no YAML/XML driver), including in `lib/php/*` bundles.
- **API Platform runs in MainController mode** (`use_symfony_listeners` left to its default `false`) in the three APIs: every custom endpoint is a state provider (GET) or processor (write) set on its operation, never a `controller:` (a custom controller bypasses the whole provider/processor chain, security included). RPC-style endpoints answering a bare JSON value return a `JsonResponse` from the processor/provider. Item `Post` operations need `throwOnNotFound: true` to answer 404 on an unknown id.
- **databox API DTOs:** Input DTOs become entities in `src/Api/Mapper/Input/*InputMapper`, applied by `InputMapperProcessor` set on each write operation; checks on the resulting entity go in `extraProperties` (`InputMapperProcessor::ENTITY_SECURITY`, `ENTITY_SECURITY_POST_VALIDATION`), since `securityPostDenormalize` would see the DTO. Entities become output DTOs in `src/Api/Mapper/Output/*OutputMapper`, applied in every format (plain JSON included) by `OutputMapperProcessor` (root) and `EmbeddedOutputNormalizer` (nested). There are no Input/OutputTransformers any more.
- **Assets are never queried in SQL.** Listing, filtering, counting or paginating assets — or rows hanging off them across assets (attributes, renditions, …) — goes through Elasticsearch with `AssetSearch::createBaseFilterQueries()`, so that the asset rights (ACL, attribute filter rules, deletion, quarantine) apply in the query. Doctrine only loads entities by already known IDs. Filtering a SQL page with a voter afterwards leaks totals and returns short pages.
- **Shared code first:** cross-app concerns (auth, config, storage, notifications, reporting, workflow) live in `lib/php/*` bundles and `lib/js/*` packages rather than being duplicated per app. When a behavior spans multiple apps, the change usually belongs in a lib, not in one app.
- **Docker networks** (`docker-compose.yml`): `proxy` (Traefik and what it routes from the front, `PS_SUBNET`), `app` (nginx ↔ php-fpm, `internal: true`), `data` (databases, queues, storage, internal services, `internal: true`), `egress` (Internet and the host for the containers not on `proxy`). A data service never goes on `proxy`; a routed service that is not on `proxy` carries `traefik.docker.network=${COMPOSE_PROJECT_NAME}_data`; a container only on internal networks gets no published port and no `extra_hosts` route to the host (see `doc/tech/01_setup.md`).
- **Auth** is centralized (Keycloak-based; see `lib/php/auth-bundle`, `lib/js/auth`, and `doc/tech/Authentication/`).
- **MCP servers** (`/mcp` of each API, for AI assistants): tools are thin wrappers that replay REST calls as internal sub-requests through `Alchemy\McpBundle\Api\ApiClient` (`lib/php/mcp-bundle`), so they never reimplement security or business rules; see `doc/tech/Development/mcp.md`.
- **databox client search** uses AQL, parsed client-side by `databox/client/src/features/search/aql/parser.ts` and server-side by the PEG grammar in `databox/api/src/Elasticsearch/AQL/` (see `doc/tech/Databox/aql.md`); keep both in sync.

## Conventions

- Frontend (every client): Next.js (App Router) + React 19 + TypeScript, Tailwind CSS v4 + Radix primitives, TanStack Query, Zustand; see the `README.md` of `databox/client`, `uploader/client`, `expose/client` and `dashboard/client`.
- **Accessible names (every client):** an icon button has an `aria-label` (a `title` or a tooltip is not enough); a field is in a `FormRow`, which names it, or has its own `aria-label`; a chevron keeps the name of its node and tells its state with `aria-expanded`; a databox screen names the browser tab with `usePageTrail()` or `useScreenTitle()`; a command shown on hover is also visible on focus.
- **Docs are compiled as MDX**: outside code, `<word>` is read as a JSX tag and `{…}` as an expression; put them in backticks in `doc/**/*.md`, in the comments of the `.env` variables and in the OpenAPI descriptions (`pnpm doc:check`, `OpenApiDescriptionsTest`).
- A **pre-commit hook** (Husky + lint-staged) runs formatting/CS on staged files; keep code lint-clean.
- New PHP shared bundles use the modern structure (`src/` + `config/` + an `AbstractBundle` class) rather than the legacy layout.
- **Tagged services: the index lives in `#[AsTaggedItem]`, written once.** A service in a tagged locator/iterator (`#[AutoconfigureTag]`, `_instanceof`) declares its index with `#[AsTaggedItem(index: …)]` — never with `defaultIndexMethod`, deprecated since Symfony 8.1. If a static method also exposes that value (`getName()`, `getKey()`, …), it returns a shared constant used by the attribute (`public const string NAME = 'index_assets';` + `#[AsTaggedItem(index: self::NAME)]` + `return self::NAME;`); if nothing calls that method, drop it from the class and the interface instead.
- **Doctrine migrations must be plain SQL.** Put schema changes _and_ data backfills in `up()`/`down()` via `addSql()` (or `$this->connection` for row-by-row transforms). Avoid `postUp()`/`preUp()` and never load entities, repositories, or services (`AbstractServiceContainerMigration`, `getEntityManager()`, `DeferredIndexListener`, …) from a migration: a migration is replayed on fresh installs long after the code it references has changed, and it breaks as soon as an entity method or column disappears (`Version20260713140456` used to call `FileMetadata::getChecksum()`, which was later removed). If a value can only be computed in PHP, read rows with `$this->connection` and write them back with parameterized SQL.
- **`UPGRADE-6.md` is not a changelog: it only lists the API BC breaks that the 6.0 release will apply.** That is, the deprecations of 5.x that become effective at 6.0 (the deprecated behaviour, endpoint, field or option is removed or changed), written in the commit that deprecates them. Never add a fix, an improvement, a new feature, a stricter validation, a corrected status code or any other change already in effect in a 5.x release, even when a client may notice it. `UPGRADE-5.md` (4.x → 5.0) is frozen.
- **`UPGRADE-*.md` only lists what the person upgrading must do or must know.** An entry describes an action (a variable to set or rename, a command to run, a service to add or remove, a configuration or client to adapt) or a change of behaviour that breaks or alters their usage (API, permissions, data deleted or refused). Never document what is handled automatically and leaves nothing to do: what a migration converts or repairs on its own, internal columns or indexes renamed or dropped, expected warnings, rollback caveats, steps meant only for deployments running a pre-release, or a reindex already covered by the full `fos:elastica:populate` of the checklist.

## Jira tickets

If Jira ticket is mentioned in a prompt, prepend it to the commit message.
