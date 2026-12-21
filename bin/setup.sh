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

export COMPOSE_PROFILES="dashboard,databox,databox-scheduler,db,elasticsearch,expose,expose-scheduler,minio,rabbitmq,redis,uploader,uploader-scheduler"
if [ -n "${REPORT_API_URL}" ]; then
    COMPOSE_PROFILES="${COMPOSE_PROFILES},report"
fi

if [ $# -gt 0 ]; then
    export CONFIGURATOR_PRESETS="$*"
fi

# A new stack is installed at the current version: its stack migrations are
# recorded without running. Run again on an installed stack, the script upgrades
# it, so it runs those it has not run yet, as bin/migrate.sh does.
if is_new_stack; then
    mark_stack_migrations_done
fi

if ! run_stack_migrations pre || ! run_migrate; then
    echo "Setup failed." >&2
    exit 1
fi

docker compose up -d $(compose_up_services)

if ! run_stack_migrations post; then
    echo "Setup failed." >&2
    exit 1
fi

echo "Done."
