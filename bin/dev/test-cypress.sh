#!/bin/bash
#
# Cypress end-to-end smoke tests against the running stack (bin/setup.sh first).
# Used by bin/dev/ci-tests.sh (.github/workflows/ci.yaml) and
# bin/dev/run-tests-in-ci-conditions.sh.
#
# Usage (from the repository root):
#   bin/dev/test-cypress.sh [--apps a,b] [--list | --prepare-only | --no-prepare]
#
#   --apps a,b       only the specs of these apps (cypress/cypress/e2e/<app>/);
#                    default: every spec
#   --list           print the selected specs and exit, without Docker
#   --prepare-only   build the Cypress image, start the services and load the
#                    expose fixtures, without running Cypress
#   --no-prepare     run Cypress only, on a stack already prepared

set -e

usage() {
    echo "Usage: bin/dev/test-cypress.sh [--apps a,b] [--list | --prepare-only | --no-prepare]" >&2
    exit 2
}

apps=
apps_set=false
mode=
while [ $# -gt 0 ]; do
    case "$1" in
        --apps)
            [ $# -ge 2 ] || usage
            apps="$2"
            apps_set=true
            shift 2
            ;;
        --apps=*)
            apps="${1#--apps=}"
            apps_set=true
            shift
            ;;
        --list|--prepare-only|--no-prepare)
            [ -z "${mode}" ] || usage
            mode="${1#--}"
            shift
            ;;
        *) usage ;;
    esac
done

E2E_DIR=cypress/cypress/e2e

if ${apps_set}; then
    dirs=()
    IFS=, read -ra selected_apps <<< "${apps}"
    for app in "${selected_apps[@]}"; do
        [ -n "${app}" ] || continue
        if [ "${app}" = lib ] || [ ! -d "${E2E_DIR}/${app}" ]; then
            echo "Unknown Cypress app: ${app}" >&2
            exit 2
        fi
        dirs+=("${E2E_DIR}/${app}")
    done
else
    dirs=("${E2E_DIR}")
fi

# Paths as seen from the WORKDIR /cypress of the Cypress image
specs=()
if [ ${#dirs[@]} -gt 0 ]; then
    mapfile -t specs < <(find "${dirs[@]}" -name '*.cy.js' | LC_ALL=C sort | sed 's|^cypress/cypress/|cypress/|')
fi

if [ ${#specs[@]} -eq 0 ]; then
    echo "No Cypress spec selected (apps: ${apps:-none}): nothing to run."
    exit 0
fi

if [ "${mode}" = list ]; then
    printf '%s\n' "${specs[@]}"
    exit 0
fi

with_expose=false
for spec in "${specs[@]}"; do
    case "${spec}" in
        cypress/e2e/expose/*) with_expose=true ;;
    esac
done

. bin/functions.sh

load-env

set -x

prepare() {
    local pids=()
    docker compose build cypress & pids+=($!)
    if ${with_expose}; then
        # The expose specs rely on the "test-pub" publication of expose/api/fixtures/Tests.yaml
        (
            docker compose up -d --wait expose-api-php --wait-timeout 200 \
                && docker compose exec -T expose-api-php su app -c "bin/console hautelook:fixtures:load -n" \
                && docker compose restart expose-api-nginx
        ) & pids+=($!)
    else
        docker compose up -d --wait expose-api-php --wait-timeout 200 & pids+=($!)
    fi
    docker compose up -d --wait databox-client databox-api-php sockudo --wait-timeout 200 & pids+=($!)
    docker compose up -d --wait uploader-client uploader-api-nginx --wait-timeout 200 & pids+=($!)
    # A bare `wait` always returns 0: wait for each job to propagate its failure.
    local pid
    for pid in "${pids[@]}"; do
        wait "${pid}"
    done
}

run() {
    local args=()
    if ${apps_set}; then
        local IFS=,
        args=(--spec "${specs[*]}")
    fi
    # The entrypoint of the cypress/included image is `cypress run`.
    docker compose run --rm cypress "${args[@]}"
}

case "${mode}" in
    prepare-only) prepare ;;
    no-prepare) run ;;
    *) prepare; run ;;
esac
