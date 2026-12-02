#!/bin/bash
# Pulls compose images, retrying on failure: ghcr.io sometimes drops a blob
# download (EOF) among the parallel pulls. The layers already pulled are kept,
# so a new attempt only fetches the rest.
#
# Usage: bin/ci-pull-images.sh [docker compose pull arguments…]

set -u

attempts=4

for attempt in $(seq 1 $attempts); do
    docker compose pull "$@" && exit 0

    if [ "$attempt" -lt "$attempts" ]; then
        delay=$((attempt * 15))
        echo "::warning::Pull failed (attempt $attempt/$attempts), retrying in ${delay}s"
        sleep "$delay"
    fi
done

echo "Pull failed after $attempts attempts"
exit 1
