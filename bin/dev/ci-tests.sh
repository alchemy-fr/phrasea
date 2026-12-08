#!/bin/bash
#
# The tests of the `setup` job of .github/workflows/ci.yaml, on the stack set
# up by `bin/setup.sh test`: the PHP suites (bin/test.sh <tier>) and Cypress
# (bin/dev/test-cypress.sh) at the same time.
#
# They do not share their data: the PHP suites run with APP_ENV=test (SQLite,
# Elasticsearch indexes suffixed with the environment, Messenger on test://),
# Cypress drives the prod stack. Redis and MinIO are the only services both use.
#
# Cypress is prepared first, alone, so that two `docker compose up` never touch
# the same services at once. Both outputs are printed live, each line prefixed
# with [php] or [cypress], and copied without prefix into ci-output/php.log and
# ci-output/cypress.log. Neither run stops the other: the exit code is 1 if
# either failed.
#
# Usage (from the repository root):
#   bin/dev/ci-tests.sh <quick|standard|release> [--apps a,b] [--no-php] [--no-cypress] [--skip-quick]
#
#   --apps a,b     the Cypress apps (bin/dev/test-cypress.sh --apps); default: every spec
#   --no-php       Cypress only
#   --no-cypress   PHP suites only
#   --skip-quick   leave out of the PHP suites what the quick tier checks
#                  (bin/test.sh --skip-quick)

set -eo pipefail

usage() {
    echo "Usage: bin/dev/ci-tests.sh <quick|standard|release> [--apps a,b] [--no-php] [--no-cypress] [--skip-quick]" >&2
    exit 2
}

tier=
apps_args=()
test_args=()
php=true
cypress=true
while [ $# -gt 0 ]; do
    case "$1" in
        --apps)
            [ $# -ge 2 ] || usage
            apps_args=(--apps "$2")
            shift 2
            ;;
        --apps=*)
            apps_args=(--apps "${1#--apps=}")
            shift
            ;;
        --no-php) php=false; shift ;;
        --no-cypress) cypress=false; shift ;;
        --skip-quick) test_args=(--skip-quick); shift ;;
        quick|standard|release)
            [ -z "${tier}" ] || usage
            tier="$1"
            shift
            ;;
        *) usage ;;
    esac
done
[ -n "${tier}" ] || usage

OUTPUT_DIR=ci-output
mkdir -p "${OUTPUT_DIR}"

# Usage: run_logged <name> <prefix> <command…>
run_logged() {
    local name="$1" prefix="$2"
    shift 2
    if [ -n "${prefix}" ]; then
        "$@" 2>&1 | tee -a "${OUTPUT_DIR}/${name}.log" | sed -u "s/^/${prefix}/"
    else
        "$@" 2>&1 | tee -a "${OUTPUT_DIR}/${name}.log"
    fi
}

prefix_php=
prefix_cypress=
if ${php} && ${cypress}; then
    prefix_php='[php] '
    prefix_cypress='[cypress] '
fi

php_status=skipped
cypress_status=skipped
: > "${OUTPUT_DIR}/php.log"
: > "${OUTPUT_DIR}/cypress.log"

if ${cypress}; then
    echo "Preparing Cypress"
    if run_logged cypress "${prefix_cypress}" bin/dev/test-cypress.sh --prepare-only "${apps_args[@]}"; then
        cypress_status=running
    else
        cypress_status="failed (preparation, exit $?)"
    fi
fi

php_pid=
cypress_pid=
if ${php}; then
    run_logged php "${prefix_php}" bin/test.sh "${tier}" "${test_args[@]}" &
    php_pid=$!
    php_status=running
fi
if [ "${cypress_status}" = running ]; then
    run_logged cypress "${prefix_cypress}" bin/dev/test-cypress.sh --no-prepare "${apps_args[@]}" &
    cypress_pid=$!
fi

# Usage: wait_status <pid>   (sets $status; not in a $(…) subshell, which
# cannot wait for the jobs of this shell)
wait_status() {
    local code=0
    wait "$1" || code=$?
    if [ "${code}" -eq 0 ]; then
        status=passed
    else
        status="failed (exit ${code})"
    fi
}

if [ -n "${php_pid}" ]; then
    wait_status "${php_pid}"
    php_status="${status}"
fi
if [ -n "${cypress_pid}" ]; then
    wait_status "${cypress_pid}"
    cypress_status="${status}"
fi

echo "PHP tests (bin/test.sh ${tier} ${test_args[*]}): ${php_status}"
echo "Cypress (bin/dev/test-cypress.sh ${apps_args[*]}): ${cypress_status}"

case "${php_status} ${cypress_status}" in
    *failed*) exit 1 ;;
esac
