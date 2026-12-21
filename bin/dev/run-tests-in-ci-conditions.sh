#!/bin/bash
#
# Reproduce a CI run locally, with an isolated compose project.
#
#   bin/dev/run-tests-in-ci-conditions.sh [quick|standard|release]   (default: standard)
#   bin/dev/run-tests-in-ci-conditions.sh --clean                     tear the CI stack down and stop
#
# quick    builds only the PHP API images and runs bin/test.sh quick (no stack)
# standard builds everything, sets the stack up, runs bin/test.sh standard + Cypress
# release  same as standard, then migrations replay + indexer e2e (bin/test.sh release)

set -e

TIER="standard"
CLEAN="0"
for arg in "$@"; do
  case "${arg}" in
    quick|standard|release) TIER="${arg}" ;;
    --clean) CLEAN="1" ;;
    *) echo "Usage: $0 [quick|standard|release] [--clean]" >&2; exit 2 ;;
  esac
done

export DOCKER_TAG=test

export COMPOSE_PROJECT_NAME=build
export PS_SUBNET=172.34.0.0/16
export PS_GATEWAY_IP=172.34.0.1
export PS_TRAEFIK_IP=172.34.255.254
export TRUSTED_PROXIES=172.34.255.254
export PHRASEA_DOMAIN=phrasea.local
export TRAEFIK_HTTPS_PORT=4442
export TRAEFIK_HTTP_PORT=8042
export HTTPS_PORT_PREFIX=':4442'
export VERIFY_SSL=false
export COMPOSE_PROFILES=databox,expose,uploader,databox-scheduler,expose-scheduler,uploader-scheduler,db,rabbitmq,redis,minio,report,mailpit,elasticsearch,dashboard,sockudo
export FIXTURES_GENERATE_IMAGES=true
# The CI stack runs with APP_ENV=prod and the public default secrets of .env
export PHRASEA_ALLOW_DEFAULT_SECRETS=1
# The S3 minimum part size, so that the e2e uploads span several parts
export S3_MULTIPART_MIN_CHUNK_SIZE=5242880
# One PostgreSQL role per application (optional in production): the CI exercises it
export DATABOX_POSTGRES_USER=databox
export DATABOX_POSTGRES_PASSWORD=databox-ci
export EXPOSE_POSTGRES_USER=expose
export EXPOSE_POSTGRES_PASSWORD=expose-ci
export UPLOADER_POSTGRES_USER=uploader
export UPLOADER_POSTGRES_PASSWORD=uploader-ci
export KEYCLOAK_POSTGRES_USER=keycloak
export KEYCLOAK_POSTGRES_PASSWORD=keycloak-ci
export REPORT_POSTGRES_USER=report
export REPORT_POSTGRES_PASSWORD=report-ci
# One MinIO user per consumer, restricted to its bucket (optional in production): the CI exercises it
export DATABOX_S3_ACCESS_KEY=databox
export DATABOX_S3_SECRET_KEY=databox-ci
export EXPOSE_S3_ACCESS_KEY=expose
export EXPOSE_S3_SECRET_KEY=expose-ci
export UPLOADER_S3_ACCESS_KEY=uploader
export UPLOADER_S3_SECRET_KEY=uploader-ci
export CONFIG_READER_S3_ACCESS_KEY=config-reader
export CONFIG_READER_S3_SECRET_KEY=config-reader-ci
export INDEXER_S3_ACCESS_KEY=indexer
export INDEXER_S3_SECRET_KEY=indexer-ci

if [[ "${CLEAN}" == "1" ]]; then
  docker compose kill
  docker compose down --volumes --remove-orphans
  exit 0
fi

restore_env_local() {
  if [[ -f .env.local.bak ]]; then
    echo "Restoring .env.local..."
    mv .env.local.bak .env.local
  fi
}
trap restore_env_local EXIT

if [[ -f .env.local ]]; then
  echo "Disabling .env.local for tests..."
  mv .env.local .env.local.bak
fi

if [[ "${TIER}" == "quick" ]]; then
  docker compose -f docker-compose.init.yml build php-fpm-base
  docker compose build databox-api-php expose-api-php uploader-api-php configurator
  bin/test.sh quick
  exit 0
fi

bin/build.sh

docker compose kill
docker compose down --volumes --remove-orphans

bin/dev/make-cert.sh
sudo PHRASEA_DOMAIN=${PHRASEA_DOMAIN} bin/dev/append-etc-hosts.sh
bin/setup.sh test
bin/migrate.sh

bin/test.sh standard

bin/dev/test-cypress.sh

if [[ "${TIER}" == "release" ]]; then
  docker compose --profile indexer build databox-indexer
  bin/dev/test-migrations.sh
  bin/dev/test-indexer-e2e.sh --timeout 300
fi
