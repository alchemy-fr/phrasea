#!/bin/sh
#
# Installs or upgrades the database of the Uploader API, whichever it needs (see
# doc/tech/Deployment/migrate.md). Run it before the workloads of every new
# version start: it changes nothing on an up-to-date stack.
#
# Usage: bin/migrate.sh

set -e

MIGRATE_APP=uploader
MIGRATE_APP_DIR=$(cd "$(dirname "$0")/.." && pwd)

# The common steps ship with the vendors, installed by the image build: only a
# development checkout may lack them, composer never runs anywhere else.
if [ ! -d "${MIGRATE_APP_DIR}/vendor" ]; then
    if [ "${APP_ENV}" != "dev" ]; then
        echo "[migrate] ${MIGRATE_APP}: ${MIGRATE_APP_DIR}/vendor is missing (APP_ENV=${APP_ENV:-unset})" >&2
        exit 1
    fi
    (cd "${MIGRATE_APP_DIR}" && composer install)
fi

. "${MIGRATE_APP_DIR}/vendor/alchemy/core-bundle/Resources/migrate/migrate.sh"
