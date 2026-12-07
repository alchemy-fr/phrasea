#!/bin/sh
#
# Installs or upgrades the database and the index of the Databox API, whichever
# its database needs (see doc/tech/Deployment/migrate.md). Run it before the
# workloads of every new version start: it changes nothing on an up-to-date stack.
#
# Usage: bin/migrate.sh

set -e

MIGRATE_APP=databox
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

is_es_ready() {
    if [ -n "${ELASTICSEARCH_USERNAME}" ]; then
        set -- -u "${ELASTICSEARCH_USERNAME}:${ELASTICSEARCH_PASSWORD}"
    fi
    [ "$(curl "$@" --write-out '%{http_code}' --silent --output /dev/null "${ELASTICSEARCH_URL}/_cat/health?h=st")" = 200 ]
}

migrate_prepare() {
    # PostgreSQL extensions, needed by the schema.
    "${CONSOLE}" app:database:configure
}

# An upgrade does not need Elasticsearch: the migrations are plain SQL.
migrate_install() {
    wait_for "Elasticsearch" is_es_ready

    # Symfony never checks the freshness of a container compiled without debug,
    # which the populate boots.
    php -d memory_limit=1G "${CONSOLE}" cache:clear --no-debug
    "${CONSOLE}" fos:elastica:reset
    php -d memory_limit=1G "${CONSOLE}" fos:elastica:populate --no-debug
}

. "${MIGRATE_APP_DIR}/vendor/alchemy/core-bundle/Resources/migrate/migrate.sh"
