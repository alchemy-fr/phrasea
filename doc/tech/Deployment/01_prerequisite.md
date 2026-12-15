---
title: Technical Prerequisites
---
# Phrasea Technical Prerequisites

## Objective

Present the technical architecture of the Phrasea software solution.

This page describes the different modules that compose it, as well as the software dependencies and external services required for its implementation.

It is intended for:

* IT departments wishing to deploy Phrasea on their infrastructure  
* Application architects seeking to integrate Phrasea  
* Technical architects seeking to integrate Phrasea  

### Phrasea Application Source

The Phrasea application source code is available on GitHub:

* [**Application Source**](https://github.com/alchemy-fr/phrasea)

### Deployment Orchestration

Phrasea can be deployed using Docker/Docker Compose or on a Kubernetes cluster. Each technology offers scalability features and has its own advantages and disadvantages. Depending on your scalability needs and infrastructure management requirements, you can select the deployment method that best suits your project.

#### Docker Compose

Enables rapid deployment of Phrasea in development or local environments. The stack includes external services such as **PostgreSQL**, **Redis**, **Elasticsearch**, and **MinIO**. With Docker Compose [**profiles**](../Configuration/01_env_var.mdx#docker-compose), you can select which services to start, offering flexibility depending on the needs of each environment. However, stack scaling will only be vertical.

**Operating System:** Linux Ubuntu 24.04 LTS, Debian 11

**Minimum required versions:** 
  - Docker: 28.5.2
  - Docker Compose: 2.40.3
  
The Docker Compose file is included in the Phrasea GitHub repository to facilitate deployment in development environments:

* [**Docker Compose Deployment**](https://github.com/alchemy-fr/phrasea/blob/main/docker-compose.yml)

You can also refer to the environment variable description [page](../Configuration/env_var#app_env) for information about available environment variables.

#### Kubernetes

Kubernetes is ideal for large-scale needs. Phrasea can be deployed on several nodes for horizontal scaling.
For Kubernetes deployments, use the available Helm charts:
* [**Phrasea Helm Deployment**](https://github.com/alchemy-fr/phrasea-helm-charts)

Minimum required versions:
  - Kubernetes: 1.29  
  - Helm: v3.17.1  

#### Note on Docker and Kubernetes deployments
The containers provided in **Docker Compose** and **Helm charts** for Phrasea are primarily designed for development and testing purposes. To ensure these containers are suitable for production, further customization is required. This includes optimizing configurations, securing access, managing resources, and implementing resilience and monitoring practices appropriate for production environments. These adjustments are essential before deploying to production.

It is strongly recommended to delegate **primary datastores**—such as **PostgreSQL** and S3-compatible object storage (served by **MinIO**)—to external managed services for improved performance, reliability, and scalability.

### Phrasea Docker Images

* **Dashboard**  
  - [Dashboard Docker Image](https://hub.docker.com/r/alchemyfr/ps-dashboard/tags)

* **Keycloak**  
  - Keycloak Docker image: maintained in [alchemy-fr/phrasea-keycloak](https://github.com/alchemy-fr/phrasea-keycloak), published to [ECR Public](https://gallery.ecr.aws/b2s9z7l1/ps-keycloak) (`public.ecr.aws/b2s9z7l1/ps-keycloak`)  
  - [Configurator Docker Image](https://hub.docker.com/r/alchemyfr/ps-configurator)

* **Databox Service**  
  - [Databox PHP API](https://hub.docker.com/r/alchemyfr/ps-databox-api-php/tags)  
  - [Databox Worker](https://hub.docker.com/r/alchemyfr/ps-databox-worker/tags)  
  - [Databox Client](https://hub.docker.com/r/alchemyfr/ps-databox-client/tags)  
  - [Databox Nginx API](https://hub.docker.com/r/alchemyfr/ps-databox-api-nginx/tags)
  - Databox indexer (local build only)

* **Uploader Service**  
  - [Uploader PHP API](https://hub.docker.com/r/alchemyfr/ps-uploader-api-php/tags)  
  - [Uploader Worker](https://hub.docker.com/r/alchemyfr/ps-uploader-worker/tags)  
  - [Uploader Client](https://hub.docker.com/r/alchemyfr/ps-uploader-client/tags)  
  - [Uploader Nginx API](https://hub.docker.com/r/alchemyfr/ps-uploader-api-nginx/tags)

* **Expose Service**  
  - [Expose PHP API](https://hub.docker.com/r/alchemyfr/ps-expose-api-php/tags)  
  - [Expose Worker](https://hub.docker.com/r/alchemyfr/ps-expose-worker/tags)  
  - [Expose Client](https://hub.docker.com/r/alchemyfr/ps-expose-client/tags)  
  - [Expose Nginx API](https://hub.docker.com/r/alchemyfr/ps-expose-api-nginx/tags)

* **Email delivery (SMTP)**

  Notifications sent by the application are delivered as emails through Symfony Mailer.
  Configure a `MAILER_DSN` (SMTP or another transport) for each API that sends notifications.

* **Report Service**  
  - Report API: maintained in [alchemy-fr/phrasea-report](https://github.com/alchemy-fr/phrasea-report), published to [ECR Public](https://gallery.ecr.aws/b2s9z7l1/ps-report-api) (`public.ecr.aws/b2s9z7l1/ps-report-api`)

### External Images
Images referenced in the Docker Compose and Helm stack are **not Phrasea images generated by Alchemy**, but are necessary for development or test deployments. As previously explained, these images are intended to be replaced by external services.
   
For the exact deployed version in the **Docker Compose** deployment context, refer to the environment value.
For the **Kubernetes** context, refer to [values.yaml](https://github.com/alchemy-fr/phrasea-helm-charts/blob/main/charts/phrasea/values.yaml).   

#### Network  
- **Traefik** reverse proxy and load balancer, including Let's Encrypt certification for some providers 
    - [Version and Setting](../Configuration/01_env_var.mdx#traefik-reverse-proxy-settings)

#### Primary Datastores

- **PostgreSQL** – relational database.
    - [Version and Setting](../Configuration/01_env_var.mdx#database-settings)

- **MinIO** – S3-compatible object storage service.
    - [Version and Setting](../Configuration/01_env_var.mdx#s3_endpoint)

#### Search Engine, Cache Server, and Application Bus

- **Redis** – in-memory database for cache management.
    - [Version and Setting](../Configuration/01_env_var.mdx#redis-cache-settings)
- **RabbitMQ** – message queue management service.
    - [Version and Setting](../Configuration/01_env_var.mdx#rabbitmq-message-broker-settings)
- **Elasticsearch** – distributed search and analytics engine.
    - [Version and Setting](../Configuration/01_env_var.mdx#elasticsearch-settings)
- **Sockudo** – WebSocket server.
    - [Version and Setting](../Configuration/01_env_var.mdx#sockudo-websocket-server-settings)
    - Its app key is public: every channel is private, and the APIs authorize a subscription (`POST /pusher/auth`) only to whoever may read the related object, anonymous visitors included on public content. Client messages are disabled (`SOCKUDO_DEFAULT_APP_ENABLE_CLIENT_MESSAGES=false`) and connections are only accepted from the client origins (`SOCKUDO_DEFAULT_APP_ALLOWED_ORIGINS`, comma-separated).

#### Additional tools useful for development and stack testing:

- **MariaDB** – relational database server used for local Matomo stack deployment.
- **PgAdmin** – management tool for PostgreSQL.
- **phpMyAdmin** – management tool for MySQL/MariaDB.
- **Mailpit** – SMTP server and mail client interface for capturing emails in development.
- **Elasticsearch-HQ** – interface for querying Elasticsearch.
- **k6** – performance load testing tool.
- **InfluxDB** – time series database used by k6.
- **Grafana** – data visualization platform for k6 test results.
- **Mendhak** – HTTP/HTTPS echo service for testing.
- **MinIO-MC** – MinIO Client, management utility for MinIO.

## Technologies Used

### Back-end

* Programming Language:  
  * Phrasea is developed in PHP with the Symfony Framework.  
  * Node.js for certain modules (indexer)

### Front-End

Clients consuming the Phrasea API are written with:
* Next.js (App Router), React 19, TypeScript
* Tailwind CSS v4, Radix primitives

### Database

* PostgreSQL is the relational database that stores and/or references the various Phrasea objects. It is a primary datastore; containers used in the Docker or K8s stack are only for development and testing. An external service is recommended in production.  
    The database server contains one database per service:  
     - Configurator Database  
     - Keycloak Database  
     - Databox Database  
     - Uploader Database  
     - Expose Database  
     - Report Database

### Search Engine

* Elasticsearch:  
  * To optimize search and indexing of assets/collections and scalability, Phrasea uses Elasticsearch.  
  * Denormalization of objects contained in the DBMS is performed in different indexes, allowing textual searches on relevant objects.

### File Management and Storage

* Object Storage:  
  * S3-type object storage is used to store assets and renditions. It is a primary datastore; MinIO used in the Docker or Kubernetes stack is only for development and testing. An external service and backup solution are recommended in production.  
* Block Storage: 
  * Local block storage is used for temporary files.
  * Network Attached Storage, NFS, or other shared storage solutions are used for sharing data between containers.
  

### User Management and Security

* Identity Management System (IAM)

Integration of Keycloak in Phrasea. More information [here](../../user/keycloak/01_phrasea-keycloak-documentation)

### Encryption

* Data in transit is encrypted via TLS/SSL to secure communications between users and the applications.

## Architecture Diagram

![Technical Information](./technical-architecture.svg)

## Infrastructure Capacity Prerequisites

Capacity requirements depend on your platform’s purpose and expected workload. The recommended CPU cores and RAM are **indicative baselines** and must be adjusted based on your specific use case. Phrasea is designed to scale horizontally, allowing you to start with modest resources and expand as needed for production workloads.

Metrics to consider:

- Phrasea service(s) deployed  
- Number of concurrent write  
- Number of concurrent read  
- Storage volume required for documents  
- Volume of document indexes  
- Number of renditions to generate  
- Expected number of versions per document  
- Number of parallel processes deployed  
- Desired SLA (Service Level Agreement)  
- Log retention period

#### Phrasea images deployed with Docker Compose and Kubernetes

CPU: 6 Cores  
RAM: 16 GB  
Disk capacity for Docker image management: 100 GB  
Disk capacity for temporary volumes: 100 GB

#### Managed Service

- PostgreSQL:

  - CPU: 2 Cores
  - RAM: 8 GB
  - Disk size: depends on needs

- Object Storage:

  - CPU: 2 Cores
  - RAM: 8 GB
  - Disk size: depends on needs

#### Production Considerations

* Security: Use TLS for all external traffic (configure Traefik with Let’s Encrypt or your own certificates).
* Monitoring: Set up logging and monitoring for capturing containers' standard output (e.g., Fluent Bit, Prometheus, Grafana).
* APM: You can use the [Sentry](https://sentry.io/welcome/) SaaS service for capturing stack errors; both front-end and back-end agents are installed in Phrasea's images.
  Set up your Sentry [credentials here](../Configuration/01_env_var.mdx#php_sentry_dsn).
  `CLIENT_SENTRY_DSN` enables the browser SDK of the clients (errors only). It sends its envelopes to the same origin route `/api/relay` of each client, which relays them to the project of that DSN only, behind a rate limit (`SENTRY_TUNNEL_RATE_LIMIT_PER_IP`, `SENTRY_TUNNEL_RATE_LIMIT_GLOBAL`, envelopes per minute). The limits are kept in memory, per client process: they are multiplied by the number of replicas.
  The DSN never reaches the browser: the SDK is given a placeholder DSN (`https://public@sentry-tunnel.invalid/0`), which `/api/relay` replaces with the real one. If a DSN was published by an earlier version, rotate its key in Sentry (Project settings > Client Keys) and enable the inbound filters of the project (browser extensions, legacy browsers, web crawlers, allowed domains).
* Content Security Policy: the clients send a policy allowing only the scripts bearing the nonce of the response, and the stack's own hosts (APIs, Keycloak, `S3_ENDPOINT` and its buckets, CloudFront, Matomo, Sockudo, Mapbox). It is only reported (`Content-Security-Policy-Report-Only`) while `CSP_REPORT_ONLY` is true, the default: check the violations (browser console, or Sentry when `CLIENT_SENTRY_DSN` is set, through the `/api/relay/csp` route of each client) before setting it to false. Add any other host serving files to the pages (another CDN, an external logo…) to `CSP_EXTRA_SOURCES` (space separated).
* Shared theme: the theme and the light / dark appearance chosen in a client apply to the others, through cookies set on their common parent domain, `PHRASEA_COOKIE_DOMAIN` (`${PHRASEA_DOMAIN}` by default). The Keycloak login pages and Account console follow them too when that domain covers the one of Keycloak. Leave it empty to keep a separate choice per client, or when the clients do not share a parent domain.
* Backups: Implement regular backups for PostgreSQL and object storage.
* Elasticsearch is not a primary datastore, but indexation time can be significant when the number of assets is large. Backing up Elasticsearch indexes allows for quick recovery after a failure. It is also advisable to use an external cluster for Elasticsearch.
* RabbitMQ database needs to be persisted in case of failure and container restart.
* API workers: size the PHP-FPM pool of each API container (`PHP_FPM_PM_*`) to its memory limit, and measure slow requests (`Server-Timing` with `SERVER_TIMING_ENABLED`, plus `db` with `SERVER_TIMING_DB_ENABLED`, NGINX timings, `SLOW_REQUEST_LOG_THRESHOLD_MS`): see [API performance](./performance.md).
