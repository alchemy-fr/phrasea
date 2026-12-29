# Infra operating tasks

## Initialization (aka migration-0)

The first time the stack is deployed we need to initialize some things:
- Create databases
- Add vhosts & permissions to rabbitmq
- etc.

All the operations are described in [`/bin/setup.sh`](@phrasea-repo/bin/setup.sh).

## Rotating the secrets of the admin clients

The public API documentation page of Databox, Expose and Uploader used to contain the secret of their admin
client. On an instance installed with version 4.5.5 or older, consider `DATABOX_ADMIN_CLIENT_SECRET`,
`EXPOSE_ADMIN_CLIENT_SECRET` and `UPLOADER_ADMIN_CLIENT_SECRET` as disclosed, and rotate them **after** the
upgrade: an older version would publish the new secrets as well.

1. Give each of the three variables a new random value (e.g. `openssl rand -hex 32`), in `.env.local` or in the
   values of the Helm chart.
2. Run `bin/migrate.sh`: it recreates the containers with the new secrets, then the `synchronize` command of the
   configurator writes them to the Keycloak clients (unless `CONFIGURATOR_CONFIGURE_KEYCLOAK` is false: change
   them in Keycloak by hand).

Until both the containers and Keycloak have the new secrets, the calls of the APIs to Keycloak (admin sign-in,
service accounts) are refused. The old secrets stop working once Keycloak is updated; the access tokens already
obtained with them stay valid until they expire.
