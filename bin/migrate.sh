#!/bin/bash
#
# Upgrade the stack to the images of the current DOCKER_TAG (see
# doc/tech/Deployment/migrate.md). Running it on an up-to-date stack changes nothing.

set -e

. bin/functions.sh

load-env
check_default_secrets

# One-shot containers of the new images, while the old version may still run.
if ! run_migrate; then
    echo "Migration failed." >&2
    exit 1
fi

docker compose up -d $(compose_up_services)

echo "Done."
