#!/bin/bash
#
# Copy every database and role of the former PostgreSQL volume of the stack
# (<project>_db) into the volume of the current POSTGRES_IMAGE
# (<project>_db_18), through a pg_dumpall made with the new client. The former
# volume is left in place, for a rollback: remove it by hand once the migration
# is checked (see doc/tech/Deployment/postgre-migration.md).
#
# bin/migrate.sh runs it on its own (stack migration
# bin/stack-migrations.d/20261215-postgresql-18.sh). Run by hand, it needs the
# stack stopped (`docker compose down`, volumes kept), before bin/migrate.sh:
# it refuses to run while another container of the stack runs.
#
# Once the restore succeeded, it writes the former major version to
# PHRASEA_MIGRATED_FROM at the root of the new volume. When it fails after
# creating the new volume, it removes it: the next run starts the copy over.
#
# Usage: bin/ops/db/migrate-postgre.sh [--force] [--stop-stack] [--no-next-steps]
#   --force          delete the new volume first if it already exists (asks for
#                    confirmation)
#   --stop-stack     stop the whole stack, not only db, once the checks pass
#   --no-next-steps  do not print the steps that follow a manual run

set -euo pipefail

FORCE=0
STOP_STACK=0
NEXT_STEPS=1
while [ $# -gt 0 ]; do
  case "$1" in
    --force) FORCE=1; shift ;;
    --stop-stack) STOP_STACK=1; shift ;;
    --no-next-steps) NEXT_STEPS=0; shift ;;
    -h|--help) sed -n '3,22p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

cd "$(dirname "$0")/../../.."

# shellcheck source=/dev/null
. bin/functions.sh
# load-env re-exports the environment through `eval`: a value holding a `$`
# (ADMIN_BASIC_AUTH_USER) looks like an unset variable to it.
set +u
load-env
set -u

OLD_VOLUME="${COMPOSE_PROJECT_NAME}_db"
NEW_VOLUME="${COMPOSE_PROJECT_NAME}_db_18"
OLD_CONTAINER="${COMPOSE_PROJECT_NAME}-pg-migrate-old"

services=$(docker compose config --services)
if ! grep -qx db <<< "${services}"; then
  echo "The db profile is not active (external PostgreSQL): nothing to migrate." >&2
  exit 1
fi

if ! docker volume inspect "${OLD_VOLUME}" > /dev/null 2>&1; then
  echo "Volume ${OLD_VOLUME} not found: nothing to migrate." >&2
  exit 1
fi

REMOVE_NEW_VOLUME=0
if docker volume inspect "${NEW_VOLUME}" > /dev/null 2>&1; then
  if [ "${FORCE}" != 1 ]; then
    echo "Volume ${NEW_VOLUME} already exists: the migration has already been made." >&2
    echo "Run again with --force to delete it and start over from ${OLD_VOLUME}." >&2
    exit 1
  fi
  read -r -p "Delete volume ${NEW_VOLUME} and everything it holds? Type yes to confirm: " answer
  if [ "${answer}" != yes ]; then
    echo "Aborted." >&2
    exit 1
  fi
  REMOVE_NEW_VOLUME=1
fi

if ! OLD_MAJOR=$(docker run --rm --entrypoint cat -v "${OLD_VOLUME}:/d:ro" "${POSTGRES_IMAGE}" /d/PG_VERSION); then
  echo "No PG_VERSION at the root of ${OLD_VOLUME}: not a PostgreSQL data directory." >&2
  exit 1
fi
NEW_MAJOR=$(docker run --rm --entrypoint printenv "${POSTGRES_IMAGE}" PG_MAJOR)
OLD_IMAGE="${OLD_POSTGRES_IMAGE:-postgres:${OLD_MAJOR}-alpine}"

echo "Migrating PostgreSQL ${OLD_MAJOR} (${OLD_VOLUME}, ${OLD_IMAGE}) to ${NEW_MAJOR} (${NEW_VOLUME}, ${POSTGRES_IMAGE})"

if [ "$(printf '%s\n%s\n' "${OLD_MAJOR}" "${NEW_MAJOR}" | sort -V | tail -n1)" = "${OLD_MAJOR}" ]; then
  echo "${OLD_VOLUME} already holds PostgreSQL ${OLD_MAJOR}, not older than ${NEW_MAJOR}: nothing to migrate." >&2
  exit 1
fi

# The containers of the project still running, db apart: one-off containers
# and services of other profiles included, which `docker compose stop` leaves.
other_running_services() {
  docker ps --filter "label=com.docker.compose.project=${COMPOSE_PROJECT_NAME}" \
    --format '{{.Label "com.docker.compose.service"}}' | { grep -vx db || true; } | sort -u
}

# What they would write during the copy is lost: they would reach the former
# PostgreSQL until it stops, then the new one before it is restored.
refuse_if_others_run() {
  local running
  running=$(other_running_services)
  if [ -n "${running}" ]; then
    echo "Containers of the stack are still running ($(paste -sd, - <<< "${running}")):" >&2
    if [ "${STOP_STACK}" = 1 ]; then
      echo "docker compose stop left them running: stop them (docker compose down, volumes kept), then run again." >&2
    else
      echo "stop them (docker compose down, volumes kept) or pass --stop-stack." >&2
    fi
    exit 1
  fi
}

if [ "${STOP_STACK}" != 1 ]; then
  refuse_if_others_run
fi

# Pulled before anything stops: a missing image would leave the stack down.
if ! docker image inspect "${OLD_IMAGE}" > /dev/null 2>&1; then
  docker pull "${OLD_IMAGE}"
fi

if [ "${STOP_STACK}" = 1 ]; then
  echo "Stopping the stack during the copy..."
  docker compose stop
  refuse_if_others_run
else
  docker compose stop db
fi
docker compose rm -f db

if [ "${REMOVE_NEW_VOLUME}" = 1 ]; then
  docker volume rm "${NEW_VOLUME}"
fi

# The dump holds the password hashes of the roles.
umask 077
DIR="./tmp/export/postgre/$(date +"%Y-%m-%d-%H-%M-%S")"
mkdir -p "${DIR}"
DUMP_FILE="${DIR}/all.sql"
RESTORE_LOG="${DIR}/restore.log"

remove_old_container() {
  docker rm -f "${OLD_CONTAINER}" > /dev/null 2>&1 || true
}

# An incomplete new volume, without PHRASEA_MIGRATED_FROM, would pass for
# PostgreSQL 18 data that never went through the copy.
NEW_VOLUME_CREATED=0
cleanup() {
  local status=$?
  remove_old_container
  if [ ${status} -ne 0 ] && [ "${NEW_VOLUME_CREATED}" = 1 ]; then
    echo "Removing ${NEW_VOLUME}, left incomplete (${OLD_VOLUME} is left untouched)..." >&2
    docker compose stop db > /dev/null 2>&1 || true
    docker compose rm -f db > /dev/null 2>&1 || true
    docker volume rm "${NEW_VOLUME}" > /dev/null || true
  fi
}
trap cleanup EXIT

echo "Starting PostgreSQL ${OLD_MAJOR} on ${OLD_VOLUME}..."
docker run -d --name "${OLD_CONTAINER}" \
  -v "${OLD_VOLUME}:/var/lib/postgresql/data" \
  -e POSTGRES_USER -e POSTGRES_PASSWORD \
  "${OLD_IMAGE}" > /dev/null

deadline=$((SECONDS + 120))
until docker exec "${OLD_CONTAINER}" pg_isready -q -h 127.0.0.1 -U "${POSTGRES_USER}" > /dev/null 2>&1; do
  if [ ${SECONDS} -ge ${deadline} ]; then
    echo "PostgreSQL ${OLD_MAJOR} still not ready after 120s:" >&2
    docker logs --tail 30 "${OLD_CONTAINER}" >&2
    exit 1
  fi
  sleep 2
done

echo "Dumping every database and role to ${DUMP_FILE}..."
docker run --rm --network "container:${OLD_CONTAINER}" \
  -e PGPASSWORD="${POSTGRES_PASSWORD}" \
  "${POSTGRES_IMAGE}" pg_dumpall -h 127.0.0.1 -U "${POSTGRES_USER}" > "${DUMP_FILE}"

if [ ! -s "${DUMP_FILE}" ] || ! grep -q '^CREATE DATABASE ' "${DUMP_FILE}"; then
  echo "${DUMP_FILE} holds no database: aborting, ${OLD_VOLUME} is left untouched." >&2
  exit 1
fi

# A clean shutdown, so that the former volume stays usable for a rollback.
docker stop -t 60 "${OLD_CONTAINER}" > /dev/null
remove_old_container

echo "Starting PostgreSQL ${NEW_MAJOR} on ${NEW_VOLUME}..."
NEW_VOLUME_CREATED=1
docker compose up -d db
wait_for_services db

echo "Restoring ${DUMP_FILE} (output in ${RESTORE_LOG})..."
# No ON_ERROR_STOP: the superuser role and its database, created by the image,
# already exist.
status=0
exec_container db "psql -U \"${POSTGRES_USER}\" -d postgres" < "${DUMP_FILE}" > "${RESTORE_LOG}" 2>&1 || status=$?

errors=$(grep 'ERROR:' "${RESTORE_LOG}" \
  | grep -v -F \
    -e "ERROR:  role \"${POSTGRES_USER}\" already exists" \
    -e "ERROR:  database \"${POSTGRES_USER}\" already exists" \
    -e "ERROR:  database \"postgres\" already exists" \
  || true)

if [ ${status} -ne 0 ] || [ -n "${errors}" ]; then
  echo "The restore failed (psql exit code ${status}), see ${RESTORE_LOG}:" >&2
  if [ -n "${errors}" ]; then
    printf '%s\n' "${errors}" >&2
  fi
  echo "${OLD_VOLUME} is left untouched." >&2
  exit 1
fi

exec_container db "printf '%s\n' '${OLD_MAJOR}' > /var/lib/postgresql/PHRASEA_MIGRATED_FROM"

if [ "${NEXT_STEPS}" = 0 ]; then
  echo "PostgreSQL ${NEW_MAJOR} now holds the databases and roles of ${OLD_VOLUME}."
  exit 0
fi

cat <<EOF

PostgreSQL ${NEW_MAJOR} now holds the databases and roles of ${OLD_VOLUME}.
Next steps:
  1. bin/migrate.sh (the configurator applies the roles and owners again)
  2. docker compose up -d, and check the applications
  3. once everything is checked, remove the former volume:
       docker volume rm ${OLD_VOLUME}
EOF
