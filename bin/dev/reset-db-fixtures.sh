#!/bin/bash

set -e

./bin/dev/reset-db.sh

. bin/functions.sh
load-env

export DEV_PHP_MEMORY_LIMIT=2G

echo "# Generating fixtures..."
echo "## Setting up configurator..."
docker compose run --rm configurator su app -c 'bin/migrate.sh'

for service in databox expose uploader; do
  echo "## Setting up ${service}..."
  docker compose run --rm ${service}-api-php su app -c 'bin/console doctrine:schema:create \
    && bin/console doctrine:migrations:sync-metadata-storage \
    && bin/console doctrine:migrations:version --delete --all --no-interaction \
    && bin/console doctrine:migrations:version --add --all --no-interaction'
done

echo "## Setting up databox..."
docker compose run --rm databox-api-php su app -c 'bin/console hautelook:fixtures:load --no-interaction \
&& FIXTURES_ANALYSIS_CACHE=1 php -d memory_limit=2G bin/console app:workspace:ingest-assets \
&& php -d memory_limit=1G bin/console cache:clear --no-debug \
&& bin/console fos:elastica:populate --no-debug'

echo "## Setting up expose..."
docker compose run --rm expose-api-php su app -c 'bin/console hautelook:fixtures:load --no-interaction'
