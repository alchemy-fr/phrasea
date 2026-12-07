#!/bin/sh

# A worker waits for RabbitMQ to accept its vhost before supervisor starts the consumers: on a
# fresh install, the vhost only exists once the configurator has run, and until then every
# consumer would fail and be restarted in a loop.
# WORKER_RABBITMQ_WAIT_TIMEOUT: seconds to wait before failing the container, 0 to not wait.

if [ "${IS_WORKER}" == "1" ] && [ "${WORKER_RABBITMQ_WAIT_TIMEOUT:-0}" != "0" ]; then
  php /docker/worker/wait-for-rabbitmq.php
fi
