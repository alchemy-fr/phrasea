#!/bin/sh

function export_env_from_file {
  if [ ! -f "$1" ]; then
      return
  fi

  set -o allexport
  source $1
  set +o allexport
}

# Export env vars from defaults
# Defined env vars take precedence, then .env.local, then .env
# Usage: load-env
function load-env {
  if [ ! -f ".env" ]; then
    >&2 echo ".env file not found at $(pwd)"
    exit 1
  fi

  tmp="/tmp/env-$(cat /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | head -c 13 ; echo '')"
  env > "${tmp}"

  export_env_from_file ".env.local"
  export_env_from_file ".env"
  export_env_from_file ".env.local"

  eval "$(
    while read -r LINE; do
      if [[ $LINE =~ ^[A-Za-z0-9_]+= ]] && [[ $LINE != '#'* ]]; then
        key=$(printf '%s\n' "$LINE"| sed 's/"/\\"/g' | cut -d '=' -f 1)
        value=$(printf '%s\n' "$LINE" | cut -d '=' -f 2- | sed 's/"/\\\"/g')
        printf '%s\n' "export $key=\"$value\""
      fi
    done < "${tmp}"
  )"

  rm -f "${tmp}"
}

# Whether the stack runs as a development one: APP_ENV=dev or the dev compose
# file in COMPOSE_FILE (see doc/tech/02_dev.md).
function is_dev_env {
  [ "${APP_ENV}" = "dev" ] && return 0
  case ":${COMPOSE_FILE}:" in
    *:docker-compose.dev.yml:*) return 0 ;;
  esac
  return 1
}

# The variables whose value versioned in .env is a working secret, without the
# __CHANGE_ME_ prefix: the published password of ADMIN_BASIC_AUTH_USER, and the
# key pair that encrypts the secrets of Databox, whose secret half is public.
VERSIONED_SECRETS="ADMIN_BASIC_AUTH_USER DATABOX_SECRETS_PUBLIC_KEY DATABOX_SECRETS_SECRET_KEY"

# The value of a variable versioned in the repository's .env. Read from git
# first, so that a .env edited in place is still compared to the public one.
# Usage: versioned_env_value <name>
function versioned_env_value {
  local name="$1"
  local content line
  content=$(git show HEAD:.env 2>/dev/null) || content=$(cat .env)
  line=$(grep -m1 "^${name}=" <<< "${content}") || return 0
  (
    unset "${name}"
    eval "${line}"
    printf '%s' "${!name}"
  )
}

# Refuse to deploy a non-development stack with the public default secrets of
# .env: values still starting with __CHANGE_ME_, and the VERSIONED_SECRETS
# left to their versioned value.
# PHRASEA_ALLOW_DEFAULT_SECRETS=1 skips the check (demonstrations, CI).
# Usage (after load-env): check_default_secrets
function check_default_secrets {
  if is_dev_env; then
    return 0
  fi
  if [ "${PHRASEA_ALLOW_DEFAULT_SECRETS}" = "1" ]; then
    >&2 echo "Warning: PHRASEA_ALLOW_DEFAULT_SECRETS=1, the default secrets are not checked."
    return 0
  fi

  local name versioned
  local defaults=()
  for name in $(compgen -e | sort); do
    if [[ "${!name}" == __CHANGE_ME_* ]]; then
      defaults+=("${name}")
    fi
  done

  for name in ${VERSIONED_SECRETS}; do
    versioned=$(versioned_env_value "${name}")
    if [ -n "${versioned}" ] && [ "${!name}" = "${versioned}" ]; then
      defaults+=("${name}")
    fi
  done

  if [ ${#defaults[@]} -eq 0 ]; then
    return 0
  fi

  >&2 echo "Refusing to deploy with the default secrets of .env (APP_ENV=${APP_ENV:-<empty>}, not a dev stack)."
  >&2 echo "Override these variables in .env.local:"
  for name in "${defaults[@]}"; do
    >&2 echo "  - ${name}"
  done
  >&2 echo "Generate ADMIN_BASIC_AUTH_USER with: htpasswd -nb admin 'my-secret-password'"
  >&2 echo "Generate the DATABOX_SECRETS_* key pair with: bin/console app:secrets:generate-key-pair (the secrets saved with another pair must be saved again)"
  >&2 echo "Set PHRASEA_ALLOW_DEFAULT_SECRETS=1 to deploy anyway (demonstration only)."
  exit 1
}

# Refuse to deploy with a secret shorter than the "# @min-length <n>" annotation
# of its variable in .env, counted in bytes. Checked in every environment, and
# PHRASEA_ALLOW_DEFAULT_SECRETS does not skip it: a key that is too short does
# not sign anything, whatever the stack is for. An empty variable is left alone.
# Usage (after load-env): check_secret_lengths
function check_secret_lengths {
  local name min value length
  local short=()
  while read -r name min; do
    value="${!name}"
    [ -n "${value}" ] || continue
    length=$(LC_ALL=C; printf '%s' "${#value}")
    if [ "${length}" -lt "${min}" ]; then
      short+=("${name}: ${length} characters, at least ${min} required")
    fi
  done < <(awk '
    /^[ \t]*#[ \t]*@min-length[ \t]+[0-9]+[ \t]*$/ { min = $NF; next }
    /^[ \t]*$/ { min = ""; next }
    /^[ \t]*(export[ \t]+)?[A-Za-z_][A-Za-z0-9_]*=/ {
      if (min != "") {
        name = $0
        sub(/^[ \t]*(export[ \t]+)?/, "", name)
        sub(/=.*/, "", name)
        print name, min
      }
      min = ""
    }
  ' .env)

  if [ ${#short[@]} -eq 0 ]; then
    return 0
  fi

  >&2 echo "Refusing to deploy: these secrets are too short."
  for name in "${short[@]}"; do
    >&2 echo "  - ${name}"
  done
  >&2 echo "They sign the temporary URLs of the APIs with HMAC SHA-256, which needs a key of 256 bits."
  >&2 echo "Generate one with: openssl rand -hex 32"
  exit 1
}

# Whether CONFIGURATOR_CONFIGURE_<NAME> is enabled, read like
# ConfiguratorFlags::isEnabled() of the configurator so that the scripts and the
# configurator agree: only 1, true, on or yes (any case) enable it; unset, empty
# or any other value disables it.
# Usage: is_configurator_enabled <name>
function is_configurator_enabled {
  local var value
  var="CONFIGURATOR_CONFIGURE_$(printf '%s' "$1" | tr '[:lower:]' '[:upper:]')"
  value=$(printf '%s' "${!var}" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')
  case "${value}" in
    1|true|on|yes) return 0 ;;
    *) return 1 ;;
  esac
}

# The services to pass to `docker compose up -d`: none (= every service of the
# active profiles) unless Keycloak configuration is disabled. Keycloak has no
# profile, so the other services are then listed explicitly, which keeps
# Compose from pulling or starting it.
# Usage: docker compose up -d $(compose_up_services)
function compose_up_services {
  if ! is_configurator_enabled keycloak; then
    docker compose config --services | grep -vx keycloak
  fi
}

# Create or update the user of the applications on the bundled Elasticsearch,
# and wait for it: `docker compose up` also runs `elasticsearch-setup`, but in
# the background. Nothing to do without the `elasticsearch` profile (external
# cluster).
# Usage: setup_elasticsearch_users
function setup_elasticsearch_users {
  if docker compose config --services | grep -qx elasticsearch-setup; then
    docker compose run --rm -T elasticsearch-setup
  fi
}

# Create or update the MinIO user of each consumer whose *_S3_ACCESS_KEY pair is
# set (minio-setup, profile `setup`). Nothing to do without the `minio` profile
# (external S3, whose keys are managed there).
# Usage: setup_minio_users
function setup_minio_users {
  if docker compose config --services | grep -qx minio; then
    docker compose run --rm -T minio-setup
  fi
}

# Whether <service> accepts connections, probed from inside its own container
# (the `data` network is not reachable from the host).
# Keep the services of this list in sync with those of wait_for_services.
# Usage: is_service_ready <service>
function is_service_ready {
  case "$1" in
    # TCP rather than the socket: the temporary server of the first
    # initialisation only listens on the socket.
    db) docker compose exec -T db sh -c 'pg_isready -q -h 127.0.0.1 -U "${POSTGRES_USER}"' ;;
    rabbitmq) docker compose exec -T rabbitmq rabbitmq-diagnostics -q check_port_connectivity ;;
    *) return 2 ;;
  esac
}

# Wait for each given service whose profile is active, up to 200s each.
# Elasticsearch and MinIO are waited for by setup_elasticsearch_users and
# setup_minio_users.
# Usage: wait_for_services <service...>
function wait_for_services {
  local enabled service deadline
  enabled=$(docker compose config --services)
  for service in "$@"; do
    case "${service}" in
      db|rabbitmq) ;;
      *) >&2 echo "No readiness probe for service ${service}"; return 1 ;;
    esac
    grep -qx "${service}" <<< "${enabled}" || continue
    echo "Waiting for ${service}..."
    deadline=$((SECONDS + 200))
    until is_service_ready "${service}" > /dev/null 2>&1; do
      if [ ${SECONDS} -ge ${deadline} ]; then
        >&2 echo "${service} still not ready after 200s"
        return 1
      fi
      sleep 2
    done
  done
}

# The infrastructure services the migrations need, among those of the active
# profiles: naming a service on the command line would start it whatever
# COMPOSE_PROFILES says (an external database, search engine or bucket).
# Keycloak has no profile: it is left out when its configuration is disabled.
# Usage: docker compose up -d $(migrate_infra_services)
function migrate_infra_services {
  local enabled service
  enabled=$(docker compose config --services)
  for service in traefik minio rabbitmq db redis elasticsearch; do
    if grep -qx "${service}" <<< "${enabled}"; then
      echo "${service}"
    fi
  done
  if is_configurator_enabled keycloak; then
    echo keycloak
  fi
}

# The APIs to migrate, among those of the active profiles: `docker compose run`
# would start the service of a disabled application anyway (a Databox without
# its Elasticsearch waiting for it, then failing).
# Fails if the Compose configuration cannot be read.
# Usage: services=$(migrate_api_services) || return
function migrate_api_services {
  local enabled service
  enabled=$(docker compose config --services) || return 1
  for service in uploader-api-php expose-api-php databox-api-php; do
    if grep -qx "${service}" <<< "${enabled}"; then
      echo "${service}"
    fi
  done
}

MIGRATE_PIDS=()
MIGRATE_CONTAINERS=()

# Force-remove the containers of the background migrations: killing the
# `docker compose run` client is not enough, the container keeps running.
function migrate_remove_containers {
  local name
  for name in "${MIGRATE_CONTAINERS[@]}"; do
    docker rm -f "${name}" > /dev/null 2>&1 || true
  done
}

function migrate_interrupted {
  # A second Ctrl+C gives up on the cleanup instead of being ignored.
  trap 'echo "Forced exit." >&2; exit 130' INT TERM

  echo >&2
  echo "Interrupted, stopping the migrations..." >&2

  local pid
  for pid in "${MIGRATE_PIDS[@]}"; do
    kill -TERM "${pid}" 2>/dev/null || true
  done
  migrate_remove_containers
  wait 2>/dev/null || true

  exit 130
}

# Install or upgrade the stack (see doc/tech/Deployment/migrate.md) with
# one-off containers (`docker compose run`) of the images the stack is about to
# run, while the previous version may still be running: the infrastructure of
# the active profiles is started, then what provisions the stack (the users of
# the bundled Elasticsearch, the configurator, the users of the bundled MinIO),
# then the bin/migrate.sh of the APIs whose profile is active, in parallel,
# their output prefixed by their service.
# Returns non-zero as soon as a provisioning step fails, or once the APIs are
# done if any of them failed.
# Usage: run_migrate
function run_migrate {
  local options=() presets=() apis=() service services status=0 pid

  services=$(migrate_api_services) || return
  if [ -n "${services}" ]; then
    mapfile -t apis <<< "${services}"
  fi
  for service in uploader-api-php expose-api-php databox-api-php; do
    if ! grep -qx "${service}" <<< "${services}"; then
      echo "${service}: profile not active, not migrated."
    fi
  done

  if [ -n "${MIGRATE_WAIT_TIMEOUT}" ]; then
    options+=(-e "MIGRATE_WAIT_TIMEOUT=${MIGRATE_WAIT_TIMEOUT}")
  fi
  if [ -n "${CONFIGURATOR_PRESETS}" ]; then
    presets+=(-e "CONFIGURATOR_PRESETS=${CONFIGURATOR_PRESETS}")
  fi

  # shellcheck disable=SC2046
  docker compose up -d $(migrate_infra_services) || return

  setup_elasticsearch_users || return
  docker compose run --rm -T "${options[@]}" "${presets[@]}" configurator su app -c bin/migrate.sh || return
  setup_minio_users || return

  # Networks, volumes and images of the APIs, one API after the other: parallel
  # runs would each create a missing network (`app` on a new stack), all of them
  # but one printing an error.
  for service in "${apis[@]}"; do
    docker compose run --rm --no-deps -T --entrypoint true "${service}" || return
  done

  MIGRATE_PIDS=()
  MIGRATE_CONTAINERS=()
  trap migrate_interrupted INT TERM

  for service in "${apis[@]}"; do
    MIGRATE_CONTAINERS+=("phrasea-migrate-$$-${service}")
    docker compose run --rm -T --name "phrasea-migrate-$$-${service}" "${options[@]}" "${service}" su app -c bin/migrate.sh \
      > >(awk -v prefix="${service} | " '{ print prefix $0; fflush() }') 2>&1 &
    MIGRATE_PIDS+=($!)
  done

  for pid in "${MIGRATE_PIDS[@]}"; do
    wait "${pid}" || status=1
  done

  trap - INT TERM

  return ${status}
}

STACK_MIGRATIONS_DIR="bin/stack-migrations.d"

# The file listing the stack migrations already run on the Compose project, one
# "<name> <phase> <date>" line each.
# Usage: stack_migrations_state_file
function stack_migrations_state_file {
  echo "var/stack-migrations/${COMPOSE_PROJECT_NAME}"
}

# Whether the Compose project holds no volume yet: a new stack, created right
# away at the current version. A failing docker command answers "not new": the
# stack migrations then run and check for themselves, rather than being
# recorded without running.
# Usage: is_new_stack
function is_new_stack {
  local volumes
  volumes=$(docker volume ls -q --filter "label=com.docker.compose.project=${COMPOSE_PROJECT_NAME}") || return 1
  [ -z "${volumes}" ]
}

# Whether the stack migration <name> already ran its <phase>.
# Usage: is_stack_migration_done <name> <phase>
function is_stack_migration_done {
  awk -v name="$1" -v phase="$2" '$1 == name && $2 == phase { found = 1 } END { exit !found }' \
    "$(stack_migrations_state_file)" 2>/dev/null
}

# Record a phase of a stack migration as run.
# Usage: record_stack_migration <name> <phase> [note]
function record_stack_migration {
  local state
  state=$(stack_migrations_state_file)
  mkdir -p "$(dirname "${state}")"
  echo "$1 $2 $(date -u +%Y-%m-%dT%H:%M:%SZ)${3:+ $3}" >> "${state}"
}

# Record both phases of every script of bin/stack-migrations.d as run, without
# running them, as `doctrine:migrations:version --add --all` does: a stack
# installed at the current version has nothing to migrate.
# Usage: mark_stack_migrations_done
function mark_stack_migrations_done {
  local script name phase
  for script in "${STACK_MIGRATIONS_DIR}"/*.sh; do
    [ -f "${script}" ] || continue
    name=$(basename "${script}" .sh)
    for phase in pre post; do
      if ! is_stack_migration_done "${name}" "${phase}"; then
        record_stack_migration "${name}" "${phase}" installed
      fi
    done
  done
}

# Run the <phase> of each script of bin/stack-migrations.d that has not run it
# yet on this Compose project, in the order of their names, as
# `bash <script> <phase>` from the root of the repository, with the environment
# of load-env (see doc/tech/Deployment/migrate.md). A script that succeeds is
# recorded and never runs that phase again; the first one that fails stops the
# run, and is retried by the next one.
# Phases: `pre` before the infrastructure starts and the components migrate,
# `post` once the stack runs the new version.
# Usage: run_stack_migrations <pre|post>
function run_stack_migrations {
  local phase="$1" script name

  case "${phase}" in
    pre|post) ;;
    *) >&2 echo "Unknown stack migration phase: ${phase}"; return 2 ;;
  esac

  for script in "${STACK_MIGRATIONS_DIR}"/*.sh; do
    [ -f "${script}" ] || continue
    name=$(basename "${script}" .sh)
    if is_stack_migration_done "${name}" "${phase}"; then
      continue
    fi
    echo "[stack-migration] ${name}: ${phase}"
    if ! bash "${script}" "${phase}"; then
      >&2 echo "[stack-migration] ${name}: ${phase} failed"
      return 1
    fi
    record_stack_migration "${name}" "${phase}"
  done
}

# execute a shell command in a container defined in docker-compose.yml
function exec_container() {
  docker compose exec -T "$1" sh -c "$2"
}

function exec_container_as() {
  docker compose exec -T "$1" su "$3" -c "$2"
}

function run_container() {
  docker compose run --rm -T "$1" sh -c "$2"
}

function run_container_as() {
  docker compose run --rm -T "$1" su "$3" -c "$2"
}

function create_db() {
  exec_container db "psql -U \"${POSTGRES_USER}\" -tc \"SELECT 1 FROM pg_database WHERE datname = '$1'\" | grep -q 1 || psql -U \"${POSTGRES_USER}\" -c \"CREATE DATABASE $1\""
}
