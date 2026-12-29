#!/bin/sh

# PHP-FPM runs whatever a FastCGI client asks for: it must only be reachable by its web server.
# PHP_FPM_LISTEN_HOST is a name of this container known on the network of that server only
# (a network alias): FPM then listens on the address the container has there, instead of on every
# interface. A name that gives none of its addresses leaves FPM on the loopback, unreachable,
# rather than open to every network.
PHP_FPM_LISTEN="9000"
PHP_FPM_HEALTHCHECK="localhost:9000"
if [ -n "${PHP_FPM_LISTEN_HOST}" ]; then
  PHP_FPM_LISTEN_ADDRESS=$(php -r '
    $local = [];
    foreach (net_get_interfaces() ?: [] as $interface) {
        foreach ($interface["unicast"] ?? [] as $unicast) {
            $local[] = $unicast["address"] ?? null;
        }
    }
    echo array_values(array_intersect(gethostbynamel($argv[1]) ?: [], $local))[0] ?? "";
  ' "${PHP_FPM_LISTEN_HOST}")
  if [ -z "${PHP_FPM_LISTEN_ADDRESS}" ]; then
    # Expected in a one-off container (docker compose run), which gets no alias and runs no FPM
    if [ "$1" = "php-fpm" ]; then
      echo "[Entrypoint] PHP_FPM_LISTEN_HOST=${PHP_FPM_LISTEN_HOST} gives no address of this container: PHP-FPM listens on the loopback only" >&2
    fi
    PHP_FPM_LISTEN_ADDRESS="127.0.0.1"
  fi
  PHP_FPM_LISTEN="${PHP_FPM_LISTEN_ADDRESS}:9000"
  PHP_FPM_HEALTHCHECK="${PHP_FPM_LISTEN}"
  unset PHP_FPM_LISTEN_ADDRESS
fi
export PHP_FPM_LISTEN
# Read by the healthcheck of the image, which does not get the environment of this script
echo "${PHP_FPM_HEALTHCHECK}" > /docker/fpm-listen
unset PHP_FPM_HEALTHCHECK

envsubst '${PHP_FPM_LISTEN} ${PHP_FPM_PM} ${PHP_FPM_PM_MAX_CHILDREN} ${PHP_FPM_PM_START_SERVERS} ${PHP_FPM_PM_MIN_SPARE_SERVERS} ${PHP_FPM_PM_MAX_SPARE_SERVERS} ${PHP_FPM_PM_MAX_REQUESTS}' \
  < /docker/app/fpm/zz-pool.conf > /usr/local/etc/php-fpm.d/zz-pool.conf
