#!/bin/bash

set -e

. bin/vars.sh

pnpm install

if ! bin/dev/sf-all.sh rm -rf var/cache/test var/cache/dev; then
  echo "Retrying composer install with sudo..."
  sudo bin/dev/sf-all.sh rm -rf var/cache/test var/cache/dev
fi

bin/dev/sf-all.sh composer install

# The bin/migrate.sh of the configurator also provisions every service of the
# stack, which is bin/setup.sh's job and needs the configurator's environment:
# only its migrations run here.
echo " configurator:$ bin/console doctrine:migrations:migrate --no-interaction"
(cd configurator && bin/console doctrine:migrations:migrate --no-interaction)

# bin/migrate.sh resumes an installation that bin/setup.sh left unfinished
# (schema created, migrations not yet marked as executed), where
# doctrine:migrations:migrate would replay every migration on the full schema.
for app in databox/api expose/api uploader/api; do
  echo " ${app}:$ bin/migrate.sh"
  (cd "${app}" && bin/migrate.sh)
done

(cd databox/api && bin/console fos:elastica:populate --no-debug)
