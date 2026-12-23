---
title: API performance
---
# API performance: PHP-FPM pool and slow requests

## PHP-FPM pool

Each API container (`databox-api-php`, `expose-api-php`, `uploader-api-php`, `configurator`) serves its requests with a
PHP-FPM pool. A worker handles one request at a time: once every worker is busy, the next requests wait in the listen
queue of FPM, even the quick ones (listing the workspaces…), until a worker is free or the gateway or the client gives
up. Behind a Kubernetes ingress, the default `proxy-read-timeout` (60 s) answers 504; the databox client gives up after
60 s ("Request timed out").

The pool is set by environment variables of the PHP containers:

| Variable                       | Default   | FPM setting            |
|--------------------------------|-----------|------------------------|
| `PHP_FPM_PM`                   | `dynamic` | `pm`                   |
| `PHP_FPM_PM_MAX_CHILDREN`      | `12`      | `pm.max_children`      |
| `PHP_FPM_PM_START_SERVERS`     | `3`       | `pm.start_servers`     |
| `PHP_FPM_PM_MIN_SPARE_SERVERS` | `2`       | `pm.min_spare_servers` |
| `PHP_FPM_PM_MAX_SPARE_SERVERS` | `6`       | `pm.max_spare_servers` |
| `PHP_FPM_PM_MAX_REQUESTS`      | `500`     | `pm.max_requests`      |

With `dynamic`, `PHP_FPM_PM_MIN_SPARE_SERVERS` ≤ `PHP_FPM_PM_START_SERVERS` ≤ `PHP_FPM_PM_MAX_SPARE_SERVERS` ≤
`PHP_FPM_PM_MAX_CHILDREN`, or FPM refuses to start.

### Sizing

Every worker may use up to `PHP_MEMORY_LIMIT` (`132M` in the images), and the opcache (256M) is shared by all the
workers of a container:

```
PHP_FPM_PM_MAX_CHILDREN × PHP_MEMORY_LIMIT + 256M ≤ memory limit of the container
```

The defaults (12 × 132M + 256M ≈ 1.8G) fit a 2Gi container. For more concurrent requests, add replicas of the API
rather than workers beyond this limit: a container over its memory limit is killed with all its requests.

### Is the pool saturated?

- The logs of the PHP container show
  `WARNING: [pool www] server reached pm.max_children setting (12), consider raising it`.
- The status page of FPM, from inside the container:

  ```bash
  kubectl exec <databox-api-php pod> -- php-fpm-healthcheck -v
  # or, with Docker Compose
  docker compose exec databox-api-php php-fpm-healthcheck -v
  ```

  `listen queue` is the number of requests waiting for a worker right now, `max listen queue` the highest since
  FPM started, `max children reached` how many times every worker was busy, `active processes` the busy workers.

## Measuring where the time goes

### Server-Timing

With `SERVER_TIMING_ENABLED=true` (default `false`: no header, and nothing is timed), every API response has a
`Server-Timing` header, shown by the browser devtools (Network > the request > Timing):

- `app`: the time PHP spent on the request, from the moment a worker got it.
- `es` (databox): the time spent in Elasticsearch requests, with their number.
- `db` (`SERVER_TIMING_DB_ENABLED=true`): the time spent in SQL queries (every Doctrine connection), with their number.

A `db` close to `app` with many queries points to N+1 queries (one query per item of a list). Only the HTTP requests
are timed, not the workers nor the commands.

### NGINX access log

The NGINX containers of databox and uploader log every request with its timings, after the usual `combined` fields:

- `rt`: the whole request, as seen by NGINX.
- `urt`: the response of PHP-FPM, time spent in the FPM listen queue included.
- `uct`: the connection to PHP-FPM.

An `urt` much longer than the `app` duration of the same request is time spent waiting for a free FPM worker: the pool
is saturated. An `app` duration close to `es` means Elasticsearch is the slow part.

### Slow request log

The APIs log a `Slow request` warning for every request longer than `SLOW_REQUEST_LOG_THRESHOLD_MS` (default `10000`,
`0` disables it), with its method, route, path (without the query string, which may hold search terms), status,
duration, the backend timings (`es`, `db`, only with `SERVER_TIMING_ENABLED`) and the peak memory. It goes to the logs of the PHP container only,
not to Sentry.

## Asset search

`GET /assets` sends two requests to Elasticsearch:

- the **hits**: the IDs of the page, sorted and highlighted. The assets are then loaded from the database. This
  request does not count the matching assets: an exact count makes Elasticsearch go through every one of them, where
  it can otherwise skip those that cannot reach the page. Without words to search, the default order is the creation
  date alone, not the score (the same for every asset), for the same reason.
- the **total**: the number of matching assets, without any hit, and with `facets=true` the facets: the aggregations
  over every matching asset. They are the expensive half of a search (one aggregation per facet, each walking every
  matching document), and do not depend on the page nor on the sort.

Elasticsearch keeps the response of the total request in its
[shard request cache](https://www.elastic.co/docs/reference/elasticsearch/configuration-reference/shard-request-cache-settings)
until the index changes: the same search by the same user (or by users with the same rights) is then answered from
the cache. The cache takes 1% of the heap by default (`indices.requests.cache.size`).

The facets are not computed with `facets=false`: the response then has no `facets` key. The databox client asks for
the facets of the first page of a search (`facets=true`), not of the next ones. A request without the parameter still
gets the facets: this default is deprecated, and from 6.0 they are only computed with `facets=true`.

The highlight only matches the criteria of the user (words searched, conditions) against the hits, not the filters
the search adds (access rights, attribute filter rules, status): see the `SEARCH_HIGHLIGHT_*` variables for the rest.

Once Elasticsearch has answered, the time is spent in PHP, building the response: a page of 50 assets is about 1,900
objects to normalize, two thirds of them attributes. That time grows with the page size (`limit`) and with the number
of attributes each asset exposes, not with the size of the index. What the assets of a page share is loaded in batches
(attributes, renditions, collection hierarchies, permissions), so the number of SQL queries does not grow with the page.

The CPU limit of the Elasticsearch container must match what the JVM believes it has: set
[`node.processors`](https://www.elastic.co/docs/reference/elasticsearch/configuration-reference/thread-pool-settings#node.processors)
to the number of CPUs granted, otherwise its thread pools are sized for every core of the host and the searches
fight for the quota. The bundled Elasticsearch of Docker Compose gets `ELASTICSEARCH_CPU_LIMIT`.
