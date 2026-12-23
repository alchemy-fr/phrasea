# UPGRADE FROM 5.x to 6.0

This document is not a change log. It is a checklist of steps to perform when upgrading from 5.x to 6.0.

## Upgrade checklist

1. Back up the PostgreSQL databases (databox, expose, uploader).
2. Apply the changes listed in the sections below.
3. Run `bin/migrate.sh`.

## Stack and deployment

### RabbitMQ delivery timeouts

The configurator now sets a delivery timeout per queue through RabbitMQ
policies (`phrasea-consumer-timeout*` on the databox, expose and uploader
vhosts), which RabbitMQ only accepts from 3.12.

- **External or managed RabbitMQ older than 3.12:** no policy is set and the
  server default (30 minutes) applies to every queue. Upgrade it to 3.12 or
  later, or raise `consumer_timeout` in its `rabbitmq.conf`, otherwise a longer
  processing is interrupted and started again.
- **Your own policies on these vhosts:** only the policy with the highest
  priority applies to a queue, and the configurator's have priorities 0 and 1.
  Add `consumer-timeout` to yours, otherwise the queues they match keep the 30
  minutes of the server default. See
  [Delivery timeout](doc/tech/Databox/workers.md#delivery-timeout).

## API

### `GET /assets` only returns the facets on demand

The databox API no longer computes the facets of a search by default: the
response of `GET /assets` only has its `facets` key with `facets=true`. Add
this parameter to the requests whose facets you read.
