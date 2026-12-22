#!/bin/bash
#
# Add the <app>-scheduler profile to the COMPOSE_PROFILES of .env.local (or
# .env) for each application it lists, then start these schedulers: without
# that profile, the periodic tasks of the application never run.
#
# Only the files are read and changed: the shell may export another
# COMPOSE_PROFILES, which does not last.

set -euo pipefail

[ "${1:-}" = post ] || exit 0

APPS="databox expose uploader"

# The COMPOSE_PROFILES of the files, without the exported one that load-env
# would prefer.
file_profiles() {
  # shellcheck disable=SC2016
  env -u COMPOSE_PROFILES bash -c '. bin/functions.sh; load-env; printf "%s" "${COMPOSE_PROFILES:-}"'
}

# Usage: has_profile <profiles> <profile>
has_profile() {
  case ",${1//[[:space:]]/}," in
    *",$2,"*) return 0 ;;
    *) return 1 ;;
  esac
}

# The applications of <profiles> whose scheduler profile is missing.
missing_schedulers() {
  local app
  for app in ${APPS}; do
    if has_profile "$1" "${app}" && ! has_profile "$1" "${app}-scheduler"; then
      echo "${app}"
    fi
  done
}

profiles=$(file_profiles)
missing=$(missing_schedulers "${profiles}")

if [ -n "${missing}" ]; then
  file=.env
  if grep -qE '^(export )?COMPOSE_PROFILES=' .env.local 2>/dev/null; then
    file=.env.local
  fi

  # The last definition is the one that applies.
  line=$(grep -nE '^(export )?COMPOSE_PROFILES=' "${file}" | tail -n1 | cut -d: -f1)
  expressions=()
  for app in ${missing}; do
    expressions+=(-e "${line}s/([=,\"' ])${app}([,\"' ]|\$)/\1${app},${app}-scheduler\2/")
  done

  backup=".env.backup-$(date +%Y%m%d-%H%M%S).local"
  cp -p "${file}" "${backup}"
  # Written in place: the file keeps its owner, its mode and its symbolic link.
  sed -E "${expressions[@]}" "${backup}" > "${file}"

  profiles=$(file_profiles)
  if [ -n "$(missing_schedulers "${profiles}")" ]; then
    cat "${backup}" > "${file}"
    rm -f "${backup}"
    echo "Could not change the COMPOSE_PROFILES of ${file}. Add these profiles to it, then run this script again:" >&2
    for app in ${missing}; do
      echo "  - ${app}-scheduler" >&2
    done
    exit 1
  fi

  for app in ${missing}; do
    echo "Profile ${app}-scheduler added to the COMPOSE_PROFILES of ${file}."
  done
  echo "Former file: ${backup}"
fi

# The `docker compose up -d` that precedes this phase did not have the profiles
# just added. An application left out of the current run is not started.
services=$(docker compose config --services)
schedulers=()
for app in ${APPS}; do
  if has_profile "${profiles}" "${app}" && grep -qx "${app}-api-php" <<< "${services}"; then
    schedulers+=("${app}-scheduler")
  fi
done

if [ ${#schedulers[@]} -eq 0 ]; then
  echo "No scheduler to start."
  exit 0
fi

COMPOSE_PROFILES="${profiles}" docker compose up -d --no-deps "${schedulers[@]}"
