#!/bin/sh
#
# Install and upgrade steps shared by the applications (see doc/tech/Deployment/migrate.md),
# sourced by the bin/migrate.sh of each application.
#
# It converges: it detects the state of the database, installs an empty one,
# resumes an interrupted installation and migrates an installed one, so it can
# be run again safely before the workloads of every new version start. It never
# drops anything: the schema of an installation is created, never updated.
#
# Set by the sourcing bin/migrate.sh:
# - MIGRATE_APP: name of the application, in the logs;
# - MIGRATE_APP_DIR: root directory of the application;
# - MIGRATE_DATABASE_URL_VAR: variable holding the database URL (default DATABASE_URL),
#   resolved like the Doctrine connection: that URL, else the POSTGRES_* variables.
#
# The application adds its own steps by defining any of these functions, which
# can use CONSOLE (the Symfony console), log and wait_for:
# - migrate_prepare: after the database creation, before the state detection;
# - migrate_install: on an installation (fresh or resumed), between the schema
#   creation and the migrations being marked as executed; it runs again when an
#   interrupted installation is resumed;
# - migrate_upgrade: on an installed database, before the migrations run.

set -e

: "${MIGRATE_APP:?}"
: "${MIGRATE_APP_DIR:?}"

CONSOLE="${MIGRATE_APP_DIR}/bin/console"
WAIT_TIMEOUT="${MIGRATE_WAIT_TIMEOUT:-300}"

log() {
    echo "[migrate] ${MIGRATE_APP}: $*"
}

# Usage: wait_for <description> <command...>
wait_for() {
    description="$1"
    shift
    deadline=$(($(date +%s) + WAIT_TIMEOUT))
    until "$@"; do
        if [ "$(date +%s)" -ge "${deadline}" ]; then
            echo "[migrate] ${MIGRATE_APP}: ${description} still not ready after ${WAIT_TIMEOUT}s, giving up" >&2
            exit 1
        fi
        log "waiting for ${description}..."
        sleep 3
    done
}

# Usage: run_step <prepare|install|upgrade>
run_step() {
    if command -v "migrate_$1" >/dev/null 2>&1; then
        log "step $1"
        "migrate_$1"
    fi
}

# The end of an installation, on a schema that matches the mapping. The
# migrations are only marked as executed at the very end: until then the
# database stays "partial", and the next run resumes the installation.
complete_install() {
    "${CONSOLE}" doctrine:migrations:sync-metadata-storage
    run_step install
    "${CONSOLE}" doctrine:migrations:version --add --all -n
}

is_postgres_ready() {
    # PHP code, not shell expansions.
    # shellcheck disable=SC2016
    php -r '
        $url = getenv($argv[1]);
        if ($url) {
            $parts = parse_url($url);
            $host = $parts["host"] ?? "db";
            $port = $parts["port"] ?? 5432;
        } else {
            $host = getenv("POSTGRES_HOST") ?: "db";
            $port = getenv("POSTGRES_PORT") ?: 5432;
        }
        exit(@fsockopen($host, (int) $port, $errno, $errstr, 2) ? 0 : 1);
    ' "${MIGRATE_DATABASE_URL_VAR:-DATABASE_URL}"
}

if [ $# -gt 0 ]; then
    echo "Usage: bin/migrate.sh (no argument: the state of the database decides between install and upgrade)" >&2
    exit 64
fi

wait_for "PostgreSQL" is_postgres_ready

"${CONSOLE}" doctrine:database:create --if-not-exists

run_step prepare

# The state is the last line: a log record printed by the console may precede it.
state=$("${CONSOLE}" alchemy:migrate:state --no-ansi)
state=$(printf '%s\n' "${state}" | tail -n 1)
log "database state: ${state}"

case "${state}" in
    fresh)
        "${CONSOLE}" doctrine:schema:create
        complete_install
        ;;
    partial)
        # Tables but no recorded migration: only an installation interrupted after the schema
        # creation is resumed. Anything else (a database restored without its migrations table,
        # an older schema, the tables of another application) is left untouched.
        if ! "${CONSOLE}" doctrine:schema:validate --skip-mapping; then
            echo "[migrate] ${MIGRATE_APP}: tables but no recorded migration, and a schema that does not match the mapping: refusing to install over them" >&2
            exit 1
        fi
        log "resuming an interrupted installation"
        complete_install
        ;;
    installed)
        "${CONSOLE}" doctrine:migrations:sync-metadata-storage
        run_step upgrade
        "${CONSOLE}" doctrine:migrations:migrate -n
        ;;
    *)
        echo "[migrate] ${MIGRATE_APP}: unexpected database state \"${state}\"" >&2
        exit 1
        ;;
esac

log "done"
