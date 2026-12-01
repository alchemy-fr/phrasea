FROM php:8.5.13-fpm-alpine3.24

# brotli-libs >= 1.2.1: CVE-2026-111497
RUN apk upgrade --no-cache musl \
    && apk add --no-cache 'brotli-libs>=1.2.1' \
    && apk add --no-cache --virtual .persistent-deps \
        fcgi \
		git \
		icu-libs \
		libzip \
		postgresql-dev \
		zlib \
    	rabbitmq-c-dev \
        gettext \
        linux-headers \
        perl

ENV APP_ENV=prod \
    PHP_MEMORY_LIMIT=132M \
    LOG_ACTION_LEVEL=error \
    WORKER_VERBOSITY= \
    APCU_VERSION=5.1.28 \
    AMQP_VERSION=2.2.0 \
    XDEBUG_VERSION=3.5.0 \
    REDIS_VERSION=6.3.0

RUN set -eux; \
	apk add --no-cache --virtual .build-deps \
		$PHPIZE_DEPS \
		icu-dev \
		libzip-dev \
		zlib-dev \
	; \
	\
	docker-php-ext-install \
		intl \
		zip \
		sockets \
		bcmath \
		pdo \
		pdo_pgsql \
	; \
	pecl install \
		apcu-${APCU_VERSION} \
		amqp-${AMQP_VERSION} \
		redis-${REDIS_VERSION} \
		xdebug-${XDEBUG_VERSION} \
	; \
	pecl clear-cache; \
	docker-php-ext-enable \
		apcu \
		amqp \
		redis \
	; \
	\
	runDeps="$( \
		scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
			| tr ',' '\n' \
			| sort -u \
			| awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }' \
	)"; \
	apk add --no-cache --virtual .api-phpexts-rundeps $runDeps; \
	apk del .build-deps

RUN export NR_INSTALL_USE_CP_NOT_LN=1 \
	&& export NR_INSTALL_SILENT=1 \
    && NR_FILE=$(curl --silent https://download.newrelic.com/php_agent/release/ | grep -o 'href=".\+newrelic-php5-.\+musl.\+">' | sed 's/href="\/php_agent\/release\///;s/">//') \
    && curl -L https://download.newrelic.com/php_agent/release/${NR_FILE} | tar -C /tmp -zx \
    && /tmp/newrelic-*/newrelic-install install \
	&& rm -rf /tmp/newrelic-* /tmp/nrinstall* \
	&& rm $PHP_INI_DIR/conf.d/newrelic.ini

COPY --from=composer:2.9.3 /usr/bin/composer /usr/bin/composer

RUN ln -s $PHP_INI_DIR/php.ini-production $PHP_INI_DIR/php.ini \
    # The session upload progress handler is exploitable before any authentication
    # (CVE-2026-109618, CVE-2026-109619) and no application relies on it.
    && printf "session.upload_progress.enabled = Off\n" > $PHP_INI_DIR/conf.d/zz-session-upload-progress.ini \
    # Read by PHP itself from the environment, so that it also applies during the image
    # builds (composer auto-scripts, documentation dump), where the entrypoint never runs.
    && printf 'memory_limit = ${PHP_MEMORY_LIMIT}\n' > $PHP_INI_DIR/conf.d/memory-limit.ini \
    # Increase process-timeout for "composer test" which downloads phpunit
    && composer config --global process-timeout 2000 \
    && adduser -D -u 1000 app \
    && printf "\nuser = app\ngroup = app\n" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && wget -O /usr/local/bin/php-fpm-healthcheck https://raw.githubusercontent.com/renatomefi/php-fpm-healthcheck/v0.5.0/php-fpm-healthcheck \
    && chmod +x /usr/local/bin/php-fpm-healthcheck \
    && printf "pm.status_path = /status\n" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    # Keep the FPM access log for real traffic only: the container healthcheck polls
    # /status every minute and NGINX already logs everything else.
    && printf "access.suppress_path[] = /status\naccess.suppress_path[] = /ping\n" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && mkdir -p /docker/entrypoint.d \
      /docker/app/conf.d \
      /etc/supervisor.d \
      /docker/worker \
      /etc/app

COPY conf.d/* /docker/app/conf.d/
COPY fpm/* /docker/app/fpm/
COPY entrypoint.sh /docker/entrypoint.sh
COPY entrypoint.d/*.sh /docker/entrypoint.d/
COPY supervisor/* /etc/supervisor.d/
COPY worker/* /docker/worker/
COPY bin/* /usr/local/bin/

# A worker exits on its own once --limit is reached, which takes less than a second on a
# backlog of small messages: with a non-zero startsecs, supervisor counts each of these exits
# as a failed start and gives up (FATAL) after startretries of them.
ENV SUPERVISOR_START_SECS=0 \
    SUPERVISOR_START_RETRIES=10 \
    SUPERVISOR_STOP_WAIT_SECS=20

# FPM pool (rendered by entrypoint.d/01-fpm-pool.sh). Every busy worker holds a request: once
# max_children are busy, the next ones wait in the listen queue until a gateway or client timeout.
# Size it so that max_children x PHP_MEMORY_LIMIT, plus the opcache shared by all the workers
# (opcache.memory_consumption), stays under the memory limit of the container:
# 12 x 132M + 256M = 1.8G for a 2Gi pod.
ENV PHP_FPM_PM=dynamic \
    PHP_FPM_PM_MAX_CHILDREN=12 \
    PHP_FPM_PM_START_SERVERS=3 \
    PHP_FPM_PM_MIN_SPARE_SERVERS=2 \
    PHP_FPM_PM_MAX_SPARE_SERVERS=6 \
    PHP_FPM_PM_MAX_REQUESTS=500

WORKDIR /srv/app

RUN chown -R app:app .

ENTRYPOINT ["/docker/entrypoint.sh"]

CMD ["php-fpm"]

HEALTHCHECK --start-interval=2s --start-period=30s --retries=50 --interval=60s --timeout=3s \
    CMD php-fpm-healthcheck || exit 1
