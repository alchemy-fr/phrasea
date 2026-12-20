#!/bin/bash
#
# Rebuild the Elasticsearch indexes of Databox (fos:elastica:populate) when they
# do not fit the current version.
#
# This is the only script that populates: a populate rebuilds everything from
# the database with the current code, so a single one covers every version
# crossed by an upgrade, and it may last for hours. When a release needs a
# reindex, do not add a second script:
# - rename this one to the date of the change: it runs again, once, on the
#   stacks that already ran it under its former name;
# - replace REQUIRED_FIELDS by fields of the new mapping, which tell an index
#   already populated by that release from an older one. For a reindex without
#   any new field, find another sign of it: without one, the indexes pass for
#   up to date and are left as they are.
#
# This phase runs once the new version is up: a worker indexing a document in
# the meantime makes Elasticsearch create a missing index under the name of its
# alias, or a missing field, with a guessed mapping.

set -euo pipefail

[ "${1:-}" = post ] || exit 0

# "<index>:<field>:<type>", from databox/api/config/packages/fos_elastica.yaml.
# The type matters: a guessed string field is a "text", never a "keyword".
REQUIRED_FIELDS="asset:fileIds:keyword asset:embeddingModel:keyword asset:declinedValues:nested attribute_entity:ancestorIds:keyword"

# Every index of databox/api/config/packages/fos_elastica.yaml but asset, which
# is checked first. A plain index under the name of an alias makes the alias
# switch of the populate fail: such an index is reset on its own.
OTHER_INDEXES="collection asset_data_template basket attribute_entity face message"

# Captured before being searched: a failing docker command stops the script
# instead of passing for "nothing to populate", which would be recorded for good.
services=$(docker compose config --services)
if ! grep -qx databox-api-php <<< "${services}"; then
  echo "Databox is not deployed (databox profile not active): nothing to populate."
  exit 0
fi

# Prints the state of the indexes: "missing", "empty" or "index" (a plain index
# instead of an alias) for the asset index, "plain <index>…" for the other
# plain indexes, "outdated <index>.<field>" for the first required field not
# mapped as expected, else "ok".
# shellcheck disable=SC2016
state=$(docker compose run --rm -T --no-deps --entrypoint sh databox-api-php -c '
  set -e
  required_fields="$1"
  other_indexes="$2"
  index_name() { echo "${ELASTICSEARCH_INDEX_PREFIX}$1_${APP_ENV:-prod}"; }
  # Prints the body, then the HTTP status on the last line.
  get() {
    if [ -n "${ELASTICSEARCH_USERNAME}" ]; then
      set -- "$1" -u "${ELASTICSEARCH_USERNAME}:${ELASTICSEARCH_PASSWORD}"
    fi
    path="$1"; shift
    curl "$@" --silent --show-error --write-out "\n%{http_code}" "${ELASTICSEARCH_URL}/${path}"
  }
  status() { printf "%s" "$1" | tail -n1; }
  unexpected() { printf "%s\n" "$1" >&2; exit 1; }

  asset=$(index_name asset)
  response=$(get "${asset}/_count")
  case "$(status "${response}")" in
    200) ;;
    404) echo missing; exit 0 ;;
    *) unexpected "${response}" ;;
  esac
  count=$(printf "%s" "${response}" | head -n1 | sed -n "s/.*\"count\":\([0-9]*\).*/\1/p")
  [ -n "${count}" ] || unexpected "${response}"

  response=$(get "_alias/${asset}")
  case "$(status "${response}")" in
    200) ;;
    404) echo index; exit 0 ;;
    *) unexpected "${response}" ;;
  esac
  if [ "${count}" = 0 ]; then echo empty; exit 0; fi

  plain=
  for index in ${other_indexes}; do
    response=$(get "_alias/$(index_name "${index}")")
    case "$(status "${response}")" in
      200) continue ;;
      404) ;;
      *) unexpected "${response}" ;;
    esac
    response=$(get "$(index_name "${index}")/_count")
    case "$(status "${response}")" in
      200) plain="${plain} ${index}" ;;
      404) ;;
      *) unexpected "${response}" ;;
    esac
  done
  if [ -n "${plain}" ]; then echo "plain${plain}"; exit 0; fi

  for required in ${required_fields}; do
    index="${required%%:*}"; type="${required##*:}"
    field="${required#*:}"; field="${field%:*}"
    response=$(get "$(index_name "${index}")/_mapping/field/${field}")
    case "$(status "${response}")" in
      200) ;;
      404) echo "outdated ${index}.${field}"; exit 0 ;;
      *) unexpected "${response}" ;;
    esac
    case "${response}" in
      *"\"${field##*.}\":{\"type\":\"${type}\""*) ;;
      *) echo "outdated ${index}.${field}"; exit 0 ;;
    esac
  done
  echo ok
' sh "${REQUIRED_FIELDS}" "${OTHER_INDEXES}")

console="php -d memory_limit=1G bin/console"
reset=
case "${state}" in
  ok) echo "The indexes of Databox are up to date: nothing to populate."; exit 0 ;;
  missing) echo "The asset index does not exist: rebuilding every index of Databox."; reset=" && ${console} fos:elastica:reset --force --no-debug" ;;
  empty) echo "The asset index is empty: rebuilding every index of Databox."; reset=" && ${console} fos:elastica:reset --force --no-debug" ;;
  index) echo "The asset index is a plain index, not left by a populate: rebuilding every index of Databox."; reset=" && ${console} fos:elastica:reset --force --no-debug" ;;
  plain\ *)
    echo "Plain indexes, not left by a populate:${state#plain}: rebuilding every index of Databox."
    for index in ${state#plain }; do
      reset="${reset} && ${console} fos:elastica:reset --index=${index} --force --no-debug"
    done
    ;;
  outdated\ *)
    echo "The mapping of ${state#outdated } is not the one of this version: rebuilding every index of Databox."
    echo "This may last for hours on a large instance. The searches use the former indexes until theirs are ready."
    ;;
  *) echo "Unexpected state of the Databox indexes: '${state}'" >&2; exit 1 ;;
esac

# As on an installation (databox/api/bin/migrate.sh): Symfony never checks the
# freshness of a container compiled without debug, which the populate boots.
# reset --force deletes the plain indexes named like an alias, which the alias
# switch of the populate would refuse; indexes in use are kept until then.
docker compose run --rm -T databox-api-php su app -c \
  "${console} cache:clear --no-debug${reset} && ${console} fos:elastica:populate --no-debug"
