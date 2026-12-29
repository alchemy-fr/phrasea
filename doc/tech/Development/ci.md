# Tests and CI tiers

Every test of the stack belongs to one of three tiers. Each tier is a plain
script that runs the same way locally (in Docker) and in GitHub Actions.

| Tier | When (GitHub Actions) | Content | Stack | Budget |
|---|---|---|---|---|
| **quick** | every push on every branch (`quick.yaml`); pull requests from forks | static checks and unit tests | none | < 8 min |
| **standard** | pull requests and pushes on `main`, `next` and `release/**`, `workflow_dispatch` (`ci.yaml`) | image builds, PHP functional suites (full PHP suites on `workflow_dispatch`) and, at the same time, the Cypress smoke of the changed apps, GHCR/ECR push | full | ≈ 30 min (tests ≈ 20–25 min) |
| **release** | tags, nightly on `main` (weekdays 03:00 UTC, skipped when `main` has not moved since the last successful release run), `workflow_dispatch` (`release.yaml`) | standard + Doctrine migrations replay (+ indexer end-to-end, disabled for now); Docker Hub publication on tags only | full + `indexer` profile | ≈ 30 min |

## What each tier runs

### quick — `bin/test.sh quick`

No service is started. Per Symfony project (`composer test:quick`):

- `var-dump-check`, PHPStan, `php-cs-fixer --dry-run` (`composer lint`)
- PHPUnit suite `unit` (`composer phpunit:unit`): plain `TestCase` classes that
  need no database, Elasticsearch, Redis or S3, under `tests/unit/`;
  everything that needs the stack is under `tests/functional/`.

Every lib in `lib/php/*` runs its own `composer test` (var-dump-check, plus
PHPUnit for the libs that have tests).

JS (`pnpm test:quick`): `pnpm lint` (eslint), `pnpm typecheck` (`tsc`),
`pnpm test` (vitest: the clients, the `databox/indexer`
unit suite, `@alchemy/api`, `@alchemy/auth`, `@alchemy/core`, `@alchemy/i18n`,
`@alchemy/theme`, `@alchemy/ui`) and `pnpm doc:check`
(`bin/dev/check-doc-mdx.mjs`: compiles `doc/**/*.md`, `doc/**/*.mdx` and the
comments of the `.env` variables as MDX, see
[Documentation builder](#documentation-builder)).

In CI the PHP part runs on the runner with `setup-php` and a Composer cache,
the JS part with pnpm; no image is built.

### standard — `bin/test.sh standard`

Needs `db`, `redis`, `elasticsearch`, `minio`, `rabbitmq` (the script starts
them). Per API, inside its image: `composer test` = `lint` + the whole PHPUnit
run (`unit` + `functional`, with the SQLite and Elasticsearch reset of
`pre-phpunit`). Then the configurator and the libs as in quick.

`bin/test.sh standard --skip-quick` (or `SKIP_QUICK_CHECKS=1`) leaves out what
the quick tier checks: each API runs only `composer phpunit:functional`, the
configurator (whose tests are all unit tests) and the libs are skipped. Quick
plus `standard --skip-quick` play every check of `standard`. The CI uses it on
pushes and pull requests, where Quick checks has already run on the commit;
the release tier (tags, which Quick checks skips, nightly) and
`workflow_dispatch` keep the full run.

Cypress (`bin/dev/test-cypress.sh`) needs the stack set up by
`bin/setup.sh test` and loads the expose fixtures first. The CI stack runs with
`APP_ENV=prod` and the default secrets of `.env`: `ci.yaml` and
`bin/dev/run-tests-in-ci-conditions.sh` set `PHRASEA_ALLOW_DEFAULT_SECRETS=1`,
otherwise `bin/setup.sh` refuses them (`check_default_secrets` in `bin/functions.sh`;
`check_secret_lengths` is never skipped, and the defaults of `.env` pass it).
They also set the `*_POSTGRES_USER`/`*_POSTGRES_PASSWORD` pairs, so that the
APIs, Keycloak and report-api connect with a role of their own, as a hardened
production would (see [Database roles](../01_setup.md#database-roles));
`bin/dev/test-migrations.sh` replays the migrations as the superuser, which
creates and drops the scratch databases. Likewise, the `*_S3_ACCESS_KEY`/
`*_S3_SECRET_KEY` pairs give the APIs, the clients and the indexer a MinIO user
restricted to their bucket (see [MinIO users](../01_setup.md#minio-users)),
created by `minio-setup` in `bin/setup.sh` and `bin/test.sh standard`.

### Cypress in CI

The *Test* step of the `setup` job runs `bin/dev/ci-tests.sh standard`
(`--skip-quick` on a push or a pull request): it prepares Cypress first
(`bin/dev/test-cypress.sh --prepare-only`: image build, `docker compose up
--wait`, expose fixtures), then runs `bin/test.sh standard [--skip-quick]`
and `bin/dev/test-cypress.sh --no-prepare` **at the same time** on the same
stack. Their outputs are interleaved, each line prefixed with `[php] ` or
`[cypress] `, and copied without prefix into `ci-output/php.log` and
`ci-output/cypress.log` (part of the `phrasea-output` artifact on failure).
Neither run stops the other; the step fails if either failed. The tests step
takes about the longest of the two (≈ 20 min each) instead of their sum.

They do not share their data: the PHP suites run with `APP_ENV=test` (SQLite,
Elasticsearch indexes suffixed with the environment, Messenger on `test://`),
Cypress drives the `prod` stack. Redis and MinIO are the only services both
use: a flake that comes from them is to be isolated (Redis prefix or
database, bucket) rather than going back to running the two in sequence.
Cypress itself stays a single process: several specs change global state of
the admin (preferences, display profiles, organisation theme, runtime config,
impersonation).

Only the specs of the apps a change concerns run (`cypress/cypress/e2e/<app>/`).
The *Cypress scope* step pipes the changed files to `bin/dev/cypress-scope.sh`,
which prints the apps, file by file, from an allow list (a path no rule
recognizes concerns every app):

| Changed path | Apps |
|---|---|
| `doc/**`, `*.md`, `LICENSE`, tests not shipped in the images (`*/api/tests/**`, `*.test.ts`, `*.test.tsx`, `__tests__/`), `.github/workflows/{quick,release,cleanup-ecr-on-branch-delete,tag_latest}.yaml` | none |
| `<app>/**`, `cypress/cypress/e2e/<app>/**` (`databox`, `uploader`, `expose`, `dashboard`) | that app |
| anything else: `lib/**`, `configurator/**`, `report/**`, `infra/**`, `bin/**`, `brand/**`, `docker-compose*.yml`, `docker-bake.hcl`, `.env*`, `package.json`, `pnpm-lock.yaml`, the rest of `cypress/`, `ci.yaml`… | every app |

The changed files are those of a pull request (its base against the merge
commit tested) or of a push on `main` (`github.event.before` against the
pushed commit). The full suite runs on a push on `release/**`, on
`workflow_dispatch`, in the release tier (tags, nightly: it also catches a
regression across apps that a selection missed), on the first push of a branch
and whenever the base cannot be fetched. No app concerned: Cypress is skipped,
as with `[skip cypress]`. The step summary lists the apps and the files that
selected them.

Locally, `bin/dev/test-cypress.sh` without option keeps running every spec:

```bash
bin/dev/test-cypress.sh --apps uploader,expose          # only these apps
bin/dev/test-cypress.sh --apps expose --list            # print the specs, no Docker
bin/dev/test-cypress.sh --prepare-only                  # build, up --wait, fixtures
bin/dev/test-cypress.sh --no-prepare --apps databox     # cypress run only
git diff --name-only main | bin/dev/cypress-scope.sh   # the apps of a change
bin/dev/ci-tests.sh standard --apps databox --skip-quick   # what the CI step runs
```

`bin/dev/run-tests-in-ci-conditions.sh` still runs the PHP suites, then every
Cypress spec, in sequence.

### Image builds

`ci.yaml` builds the images with `docker buildx bake` and
[`docker-bake.hcl`](../../../docker-bake.hcl), one runner per group (`php`:
configurator and the three APIs; `node`: the Next.js clients and
`databox/indexer`). Each job first builds and pushes the base images of its
group (`php-base`, `node-base`: `infra/docker/*`), then the images built FROM
them, on the same builder. Each image is pushed to GHCR tagged with the commit
sha, next to its registry cache (`:build-cache-1`).

The bases are not passed as `target:` named contexts: a base inlined that way
gets a new cache key in every BuildKit session from its first step reading its
local context (`COPY entrypoint.sh`), so every image built on it would be
rebuilt on each run.

Always pass `-f docker-bake.hcl`: without it, bake also reads
`docker-compose.yml`, whose services share some target names.

Without `REGISTRY_NAMESPACE` and `DOCKER_TAG`, the images are tagged
`localhost:5000/ps-<name>:dev`: a local build neither starts from the published
bases nor overwrites the published images. `ci.yaml` sets both and checks that
every tag of the group starts with its `REGISTRY_NAMESPACE` before building.

```bash
docker buildx bake -f docker-bake.hcl --print          # resolved configuration
```

### Image versions

The API images (`*-api-php`, `*-worker`) carry their version in
`PHRASEA_VERSION` and their commit in `PHRASEA_COMMIT`, both computed by the
*Compute version* step of the `build` job and passed to bake as build args:

| Build | `PHRASEA_VERSION` | `PHRASEA_COMMIT` |
|---|---|---|
| tag (`release.yaml` calls `ci.yaml`, `github.ref_type` is `tag`) | the tag name (`5.0.0`, `5.0.0-rc1`) | `github.sha` |
| branch push, nightly | `<branch>@<sha 7 characters>` (`main@34886e8`) | `github.sha` |
| pull request | `<source branch>@<head sha 7 characters>` | the head of the source branch (the merge commit is on no branch) |
| local build without the build args | `dev` | empty |

`SENTRY_RELEASE` stays the commit sha: the Sentry releases (sourcemaps,
regressions) are named after it.

The APIs serve them on the public route `GET /_health/version` of core-bundle
(`{"version": "5.0.0", "commit": "<sha>"}`, `commit` is `null` when empty) and
as `info.version` of their OpenAPI documentation (`/docs.jsonopenapi`); the
dashboard shows the version of each API on its card to signed-in users.

The images are tagged with the commit sha on GHCR, so a branch build of the
same commit overwrites those of the tag build. Before tagging them for Docker
Hub, `publish-dockerhub` (`release.yaml`) checks that every pulled
`*-api-php` and `*-worker` image has `PHRASEA_VERSION` equal to the tag name,
and fails otherwise: rerun the release workflow on the tag.

Right after `bin/setup.sh test`, the `setup` job runs `bin/migrate.sh` once: an
upgrade of an up-to-date stack must converge without migrating or breaking
anything (see [Install and upgrade](../Deployment/migrate.md)).

### Keycloak and report-api in CI

The Keycloak and report-api images are built outside this repository and are
pulled from `public.ecr.aws`. Anonymous pulls from the shared GitHub runners
hit its rate and data limits, so `ci.yaml` logs in to ECR Public with the
`AWS_ECR_ACCESS_KEY_ID`/`AWS_ECR_ACCESS_KEY_SECRET` secrets before pulling.

Outside the CI, a stack can still run without them:
`CONFIGURATOR_CONFIGURE_KEYCLOAK=false` and an empty `REPORT_API_URL` make
`bin/setup.sh` and `bin/test.sh` leave out Keycloak (`compose_up_services` in
`bin/functions.sh`: Keycloak has no profile, so the other services are listed
explicitly) and the `report` profile, and the configurator skip its Keycloak
configuration and migrations (`KeycloakMigrationTrait`). The PHP suites pass
that way, but Cypress and the indexer end-to-end log in through Keycloak.

### Image push

The ECR Public push of `ci.yaml` and the Docker Hub pushes of `release.yaml`
go through `bin/ci-push-images.sh`: one image at a time, with up to 5 attempts
(30, 60, 90 then 120 s apart), because a parallel push exceeds the request rate
limit of ECR Public (`Rate exceeded`). A new attempt skips the layers already
pushed. If the failures go on: `max-concurrent-uploads` in the dockerd
configuration, or the ECR Public quotas in Service Quotas (us-east-1).

The pulls from GHCR (`ci.yaml`, `release.yaml`) go through
`bin/ci-pull-images.sh`, with up to 4 attempts (15, 30 then 45 s apart):
ghcr.io sometimes drops a blob download (`EOF`) among the parallel pulls. A
new attempt keeps the layers already pulled.

### release — `bin/test.sh release`

`standard`, then:

- `bin/dev/test-migrations.sh`: replays every Doctrine migration of each API on
  an empty PostgreSQL database and runs `doctrine:schema:validate`.
  `bin/setup.sh` never replays migrations (it uses `doctrine:schema:create`),
  so this is the only proof that a fresh install works. Non-blocking in CI
  until the current mapping/migrations drift is fixed.
- `bin/dev/test-indexer-e2e.sh`: provisions a fixture tree, indexes it through
  the real databox API, checks the result, indexes again and checks
  idempotence (up to 5 minutes). Not run by `ci.yaml` for now: the assets of
  the first indexation come out without their `indexer://` key.

## Running locally

Everything goes through Docker (see the root `CLAUDE.md`):

```bash
bin/test.sh quick                      # no stack needed
bin/setup.sh && bin/test.sh standard   # or bin/test.sh (default)
bin/setup.sh && bin/test.sh standard --skip-quick   # functional suites only
bin/setup.sh && bin/test.sh release
bin/dev/test-cypress.sh                # Cypress alone, stack up (--apps a,b: some apps)
```

One project at a time:

```bash
dc run --rm --no-deps databox-api-php su app -c "composer test:quick"
dc run --rm --no-deps databox-api-php su app -c "composer phpunit:unit"
dc run --rm databox-api-php su app -c "composer phpunit:functional"   # stack up
dc run --rm --entrypoint sh dev -c "su app -c 'pnpm test:quick'"
```

`bin/dev/run-tests-in-ci-conditions.sh [quick|standard|release]` rebuilds the
images and reproduces the CI run in an isolated compose project.

## Adding a test

- PHP tests of an API live under `tests/unit/` (namespace `App\Tests\Unit\`)
  or `tests/functional/` (namespace `App\Tests\Functional\`); the directory
  is the suite, `phpunit.xml.dist` lists nothing else. A plain `TestCase` that
  needs no service goes in `unit`; anything that boots the kernel or touches
  the database, Elasticsearch, Redis or S3 goes in `functional`. A unit test
  never depends on a functional helper (the reverse is fine). Shared input
  files stay in `tests/fixtures/`.
- A JS package gets tests by adding a `test` script (`vitest run`) and a
  `vitest.config.ts`; turbo picks it up in `pnpm test`.
- Heavy scenarios (full-stack, minutes long) go in a script under `bin/dev/`
  and are wired in `bin/test.sh release` and in the release steps of
  `ci.yaml`.

## Actions and token of the workflows

The jobs that publish the images hold the registry credentials, so a workflow runs nothing it has
not been given:

- an action is pinned by the SHA of its commit, with its version in a comment
  (`uses: actions/checkout@d23441a… # v6.1.0`): a tag can be moved to another commit, a SHA cannot.
  Upgrading an action means changing both;
- each workflow declares `permissions: contents: read` (none at all when it never reads the
  repository), and a job that needs more from its `GITHUB_TOKEN` declares it itself (`packages:
  write` to push the images to GHCR, `packages: read` to pull them, `pull-requests: read`…). The
  `pipeline` job of `release.yaml` repeats what the jobs of `ci.yaml` declare, since a called
  workflow gets no more than its caller.

## Commit markers (push events only)

`[skip test]` skips setup, PHP tests and Cypress; `[skip php-test]` and
`[skip cypress]` skip one of them. They read the head commit message, which is
empty on `pull_request`, `schedule` and `workflow_dispatch`, so the tests
always run there. The native `[skip ci]` still skips every workflow.

## Documentation builder

`ci.yaml` triggers `alchemy-fr/phrasea-documentation-builder` (`documentation`
job) once the `setup` job has passed, tests included (`[skip test]` lets it
through). The builder pulls the images it reads `/srv/app/doc` from (`databox`,
`expose` and `uploader` `api-php`, `configurator`) from GHCR, tagged with the
commit sha, and checks out the branch for `doc/` (so the branch name cannot
contain a `/`). It runs:

- on every push on `main`;
- on a push on `next` or `release/**` whose commits contain `[documentation]`;
- on a pull request from this repository when one of its commits contains
  `[documentation]` (on each update of the pull request);
- on demand: `workflow_dispatch` of `ci.yaml` with the `documentation` input,
  which also works on a branch without a pull request.

Tags are left to `release.yaml`, which triggers the builder after the Docker
Hub publication to rebuild every released version.

The builder compiles every page as MDX, the `.md` ones included: outside code,
a `<word>` is a JSX tag and `{…}` a JavaScript expression, which fail the build
of the whole documentation or vanish from the page. Put them in backticks
(`` `<application>/<queue>=<seconds>` ``). This applies to `doc/**`, to the
comments of the `.env` variables (they become the page `_env_variables.md`) and
to the OpenAPI descriptions and summaries of the three APIs (attributes of the
resources, PHPDoc of the properties). `pnpm doc:check` (quick tier) checks the
first two, `OpenApiDescriptionsTest` (functional suite of each API) the third.
A page that needs a JSX component or an `import` is a `.mdx`.
