#!/bin/bash
#
# Elasticsearch 9: the bundled Elasticsearch keeps its data in a new volume,
# <project>_elasticsearch9, which starts empty, and a new external cluster
# starts empty too. Rebuild every index of Databox (fos:elastica:populate) when
# its asset index is missing, holds no document, or is not the alias that a
# populate leaves; an index already populated is left as it is.
#
# This phase runs once the new version is up: a worker indexing an asset in
# the meantime makes Elasticsearch create a plain index under the name of the
# alias, with a few documents and a guessed mapping.

set -euo pipefail

[ "${1:-}" = post ] || exit 0

# Captured before being searched: a failing docker command stops the script
# instead of passing for "nothing to populate", which would be recorded for good.
services=$(docker compose config --services)
if ! grep -qx databox-api-php <<< "${services}"; then
  echo "Databox is not deployed (databox profile not active): nothing to populate."
  exit 0
fi

# Prints the number of documents of the asset index, "missing", or "index"
# when that name is a plain index instead of an alias.
# shellcheck disable=SC2016
count=$(docker compose run --rm -T --no-deps --entrypoint sh databox-api-php -c '
  set -e
  index="${ELASTICSEARCH_INDEX_PREFIX}asset_${APP_ENV:-prod}"
  if [ -n "${ELASTICSEARCH_USERNAME}" ]; then
    set -- -u "${ELASTICSEARCH_USERNAME}:${ELASTICSEARCH_PASSWORD}"
  fi
  body=$(curl "$@" --silent --show-error --write-out "\n%{http_code}" "${ELASTICSEARCH_URL}/${index}/_count")
  case "$(printf "%s" "${body}" | tail -n1)" in
    200) ;;
    404) echo missing; exit 0 ;;
    *) printf "%s\n" "${body}" >&2; exit 1 ;;
  esac
  alias=$(curl "$@" --silent --show-error --output /dev/null --write-out "%{http_code}" "${ELASTICSEARCH_URL}/_alias/${index}")
  case "${alias}" in
    200) printf "%s" "${body}" | head -n1 | sed -n "s/.*\"count\":\([0-9]*\).*/\1/p" ;;
    404) echo index ;;
    *) echo "Unexpected status of the alias ${index}: ${alias}" >&2; exit 1 ;;
  esac
')

case "${count}" in
  missing) echo "The asset index does not exist: rebuilding every index of Databox." ;;
  0) echo "The asset index is empty: rebuilding every index of Databox." ;;
  index) echo "The asset index is a plain index, not left by a populate: rebuilding every index of Databox." ;;
  ''|*[!0-9]*) echo "Unexpected document count of the asset index: '${count}'" >&2; exit 1 ;;
  *) echo "The asset index holds ${count} documents: nothing to populate."; exit 0 ;;
esac

# As on an installation (databox/api/bin/migrate.sh): Symfony never checks the
# freshness of a container compiled without debug, which the populate boots.
# reset --force deletes the plain indexes named like an alias, which the alias
# switch of the populate would refuse.
docker compose run --rm -T databox-api-php su app -c \
  'php -d memory_limit=1G bin/console cache:clear --no-debug && php -d memory_limit=1G bin/console fos:elastica:reset --force --no-debug && php -d memory_limit=1G bin/console fos:elastica:populate --no-debug'
