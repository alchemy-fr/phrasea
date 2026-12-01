#!/bin/bash
#
# The apps whose Cypress specs (cypress/cypress/e2e/<app>/) a change concerns.
# Reads the changed paths (relative to the repository root, one per line) on
# stdin and prints the apps, sorted and comma-separated, or nothing when no
# app is concerned. Used by .github/workflows/ci.yaml.
#
# Allow list: a path no rule recognizes concerns every app.
#   - ignored: doc/, Markdown, LICENSE, tests not shipped in the images,
#     workflows without effect on the CI stack;
#   - <app>/ and cypress/cypress/e2e/<app>/: that app;
#   - anything else (lib/, configurator/, infra/, bin/, docker-compose*.yml,
#     the rest of cypress/, ci.yaml…): every app.
#
# Usage:
#   git diff --name-only <base> HEAD | bin/dev/cypress-scope.sh [--explain]
#   bin/dev/cypress-scope.sh --all
#
#   --all       print every app, without reading stdin
#   --explain   also print "<app|all|ignored><TAB><path>" for each path on stderr

set -euo pipefail

cd "$(dirname "$0")/../.."

all=false
explain=false
for arg in "$@"; do
    case "${arg}" in
        --all) all=true ;;
        --explain) explain=true ;;
        *) echo "Usage: bin/dev/cypress-scope.sh [--all] [--explain]" >&2; exit 2 ;;
    esac
done

mapfile -t apps < <(find cypress/cypress/e2e -mindepth 1 -maxdepth 1 -type d ! -name lib -printf '%f\n' | LC_ALL=C sort)

print_apps() {
    local IFS=,
    if [ $# -gt 0 ]; then
        echo "$*"
    fi
}

if ${all}; then
    print_apps "${apps[@]}"
    exit 0
fi

# Returns the scope of a path: an app, "all" or "ignored".
scope_of() {
    local path="$1" app
    case "${path}" in
        doc/*|*.md|LICENSE \
        |*/api/tests/*|*.test.ts|*.test.tsx|__tests__/*|*/__tests__/* \
        |.github/workflows/quick.yaml|.github/workflows/release.yaml \
        |.github/workflows/cleanup-ecr-on-branch-delete.yaml|.github/workflows/tag_latest.yaml)
            echo ignored
            return
            ;;
    esac
    for app in "${apps[@]}"; do
        case "${path}" in
            "${app}"/*|cypress/cypress/e2e/"${app}"/*)
                echo "${app}"
                return
                ;;
        esac
    done
    echo all
}

declare -A selected=()
everything=false
while IFS= read -r path || [ -n "${path}" ]; do
    [ -n "${path}" ] || continue
    scope=$(scope_of "${path}")
    if ${explain}; then
        printf '%s\t%s\n' "${scope}" "${path}" >&2
    fi
    case "${scope}" in
        ignored) ;;
        all) everything=true ;;
        *) selected["${scope}"]=1 ;;
    esac
done

if ${everything}; then
    print_apps "${apps[@]}"
    exit 0
fi

result=()
for app in "${apps[@]}"; do
    if [ -n "${selected[${app}]:-}" ]; then
        result+=("${app}")
    fi
done
print_apps "${result[@]}"
