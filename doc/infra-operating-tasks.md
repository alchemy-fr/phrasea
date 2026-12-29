# Infra operating tasks

## Initialization (aka migration-0)

The first time the stack is deployed we need to initialize some things:
- Create databases
- Add vhosts & permissions to rabbitmq
- etc.

All the operations are described in [`/bin/setup.sh`](../bin/setup.sh).

## Client configuration

Many containers require the [`/configs/config.json`](../configs/config.json) to be mounted inside itself.
This file is parsed and compiled during the container boot (container's entrypoint actually) in order to gain performance.
Thus, after any change in this file, the container must be restarted (or recreated) to take the new configuration into account.
This is the same behaviour as the environment variable change. 

## Rotating the secrets of the admin clients

The public API documentation page of Databox, Expose and Uploader used to contain the secret of their admin
client. On an instance installed with version 3.10.4 or older, consider `DATABOX_ADMIN_CLIENT_SECRET`,
`EXPOSE_ADMIN_CLIENT_SECRET` and `UPLOADER_ADMIN_CLIENT_SECRET` as disclosed, and rotate them **after** the
upgrade: an older version would publish the new secrets as well.

1. Give each of the three variables a new random value (e.g. `openssl rand -hex 32`), in `.env.local` or in the
   values of the Helm chart.
2. Recreate the containers with the new secrets, then write them to the Keycloak clients with the configurator:

   ```bash
   docker compose up -d
   docker compose run --rm configurator bin/console synchronize
   ```

Until both the containers and Keycloak have the new secrets, the calls of the APIs to Keycloak (admin sign-in,
service accounts) are refused. The old secrets stop working once Keycloak is updated; the access tokens already
obtained with them stay valid until they expire.
