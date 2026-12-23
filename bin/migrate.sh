#!/bin/bash
#
# Upgrade the stack to the images of the current DOCKER_TAG (see
# doc/tech/Deployment/migrate.md). Running it on an up-to-date stack changes nothing.

set -e

. bin/functions.sh

load-env
check_default_secrets
check_secret_lengths

# The `pre` stack migrations, then one-shot containers of the new images, while
# the old version may still run (unless a stack migration stopped it).
if ! run_stack_migrations pre || ! run_migrate; then
    echo "Migration failed." >&2
    exit 1
fi

docker compose up -d $(compose_up_services)

if ! run_stack_migrations post; then
    echo "Migration failed." >&2
    exit 1
fi

echo "Done."
