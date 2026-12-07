#!/bin/sh
#
# Provisions the services of the stack (databases, RabbitMQ vhosts, buckets,
# Keycloak realm) and installs or upgrades the database of the configurator,
# whichever it needs (see doc/tech/Deployment/migrate.md). Run it before the
# migration of the APIs, for every new version: it can be run again safely.
#
# Usage: bin/migrate.sh
#
# CONFIGURATOR_PRESETS: space-separated presets passed to the configure command
# (e.g. "test" or "dev").

set -e

MIGRATE_APP=configurator
MIGRATE_APP_DIR=$(cd "$(dirname "$0")/.." && pwd)
MIGRATE_DATABASE_URL_VAR=CONFIGURATOR_DATABASE_URL

# The common steps ship with the vendors, installed by the image build: only a
# development checkout may lack them, composer never runs anywhere else.
if [ ! -d "${MIGRATE_APP_DIR}/vendor" ]; then
    if [ "${APP_ENV}" != "dev" ]; then
        echo "[migrate] ${MIGRATE_APP}: ${MIGRATE_APP_DIR}/vendor is missing (APP_ENV=${APP_ENV:-unset})" >&2
        exit 1
    fi
    (cd "${MIGRATE_APP_DIR}" && composer install)
fi

# Usage: configure [option...]
configure() {
    configure_presets=""
    for configure_preset in ${CONFIGURATOR_PRESETS}; do
        configure_presets="${configure_presets} --preset ${configure_preset}"
    done
    # shellcheck disable=SC2086
    "${CONSOLE}" configure -vvv ${configure_presets} "$@"
}

# configure --install builds the current state of every service, so the
# migrations (Keycloak ones included) are only marked as executed afterwards.
migrate_install() {
    configure --install
}

# Provisions what the new version adds, before its migrations run.
migrate_upgrade() {
    configure
}

. "${MIGRATE_APP_DIR}/vendor/alchemy/core-bundle/Resources/migrate/migrate.sh"
