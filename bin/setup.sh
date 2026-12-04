#!/bin/bash
#
# Install the stack (see doc/tech/Deployment/migrate.md). Running it again on
# an installed stack upgrades it.
#
# Usage: bin/setup.sh [preset...]   (presets of the configurator, e.g. "test" or "dev";
#                                    CONFIGURATOR_PRESETS without any argument)

set -e

. bin/functions.sh

load-env
check_default_secrets

export COMPOSE_PROFILES="dashboard,databox,db,elasticsearch,expose,minio,rabbitmq,redis,uploader"
if [ -n "${REPORT_API_URL}" ]; then
    COMPOSE_PROFILES="${COMPOSE_PROFILES},report"
fi

if [ $# -gt 0 ]; then
    export CONFIGURATOR_PRESETS="$*"
fi

if ! run_migrate; then
    echo "Setup failed." >&2
    exit 1
fi

docker compose up -d $(compose_up_services)

echo "Done."
