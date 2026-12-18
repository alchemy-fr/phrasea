#!/bin/bash
#
# PostgreSQL 18: copy every database and role of the former volume of the
# bundled PostgreSQL (<project>_db) into the volume of PostgreSQL 18
# (<project>_db_18), with bin/ops/db/migrate-postgre.sh. The stack is stopped
# meanwhile: what the applications would write during the copy would be lost.
# Nothing to do with an external PostgreSQL (see
# doc/tech/Deployment/postgre-migration.md).

set -euo pipefail

[ "${1:-}" = pre ] || exit 0

OLD_VOLUME="${COMPOSE_PROJECT_NAME}_db"
NEW_VOLUME="${COMPOSE_PROJECT_NAME}_db_18"

# Captured before being searched: a failing docker command stops the script
# instead of passing for "nothing to migrate", which would be recorded for good.
services=$(docker compose config --services)
volumes=$(docker volume ls -q)

if ! grep -qx db <<< "${services}"; then
  echo "No bundled PostgreSQL (db profile not active): nothing to migrate."
  exit 0
fi

if ! grep -qx "${OLD_VOLUME}" <<< "${volumes}"; then
  echo "No volume ${OLD_VOLUME}: nothing to migrate."
  exit 0
fi

if grep -qx "${NEW_VOLUME}" <<< "${volumes}"; then
  # Exit code 3: no PHRASEA_MIGRATED_FROM. Any other failure (docker, image)
  # stops here: it says nothing of what the volume holds.
  status=0
  migrated_from=$(docker run --rm --entrypoint sh -v "${NEW_VOLUME}:/d:ro" "${POSTGRES_IMAGE}" \
    -c 'if [ -f /d/PHRASEA_MIGRATED_FROM ]; then cat /d/PHRASEA_MIGRATED_FROM; else exit 3; fi') || status=$?
  if [ ${status} -eq 0 ]; then
    echo "${NEW_VOLUME} already holds the data of PostgreSQL ${migrated_from} (${OLD_VOLUME}): nothing to migrate."
    echo "Remove ${OLD_VOLUME} once everything is checked: docker volume rm ${OLD_VOLUME}"
    exit 0
  fi
  if [ ${status} -ne 3 ]; then
    echo "Could not read ${NEW_VOLUME} (exit code ${status}): nothing changed, run bin/migrate.sh again once fixed." >&2
    exit 1
  fi
  cat >&2 <<MSG
Both ${OLD_VOLUME} (former PostgreSQL) and ${NEW_VOLUME} (PostgreSQL 18) exist,
but ${NEW_VOLUME} holds no PHRASEA_MIGRATED_FROM: either the stack started on
PostgreSQL 18 before the copy (empty databases), or the copy was made by a
bin/ops/db/migrate-postgre.sh that did not write that file yet.
Check which databases ${NEW_VOLUME} holds before choosing (${OLD_VOLUME} is the
copy to keep while in doubt):
- If ${NEW_VOLUME} holds nothing to keep, copy the former data into it again:
    docker compose down
    bin/ops/db/migrate-postgre.sh --force
  then run bin/migrate.sh again.
- If the copy of your data is already in ${NEW_VOLUME}, remove the former volume:
    docker volume rm ${OLD_VOLUME}
MSG
  exit 1
fi

# The stack is stopped by the script itself, once it has checked that it can
# make the copy.
bin/ops/db/migrate-postgre.sh --stop-stack --no-next-steps
