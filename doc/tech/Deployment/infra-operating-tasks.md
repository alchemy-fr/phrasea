# Infra operating tasks

## Initialization and upgrades

The first time the stack is deployed we need to initialize some things:
- Create databases
- Add vhosts, users & permissions to rabbitmq
- Create the S3 buckets and the Keycloak realm, roles and clients
- etc.

Each image does it through its `bin/migrate.sh` script, which also
provisions what a new version adds and runs the migrations on an upgrade. Its
steps, the order between the components and how Docker Compose
([`/bin/setup.sh`](@phrasea-repo/bin/setup.sh),
[`/bin/migrate.sh`](@phrasea-repo/bin/migrate.sh)) and the Helm chart hooks run
it are described in [Install and upgrade](./migrate.md).

The configurator `configure` command, run on every upgrade, also replays the RabbitMQ configuration
(vhosts, the user of each vhost and its permissions, `s3events` exchange, queue and binding, `phrasea-consumer-timeout*` policies of the application
vhosts, see [Delivery timeout](../Databox/workers.md#delivery-timeout)): a missing vhost (renamed in the configuration, RabbitMQ
recreated or emptied) is recreated without manual intervention. It only runs while `CONFIGURATOR_CONFIGURE_RABBITMQ`
is true.
