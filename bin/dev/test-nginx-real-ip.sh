#!/usr/bin/env bash
# Checks ps-real-ip, which turns TRUSTED_PROXIES into the nginx real_ip directives of the API nginx
# images (infra/docker/nginx-fpm-base, infra/docker/nginx-cache-purge): both copies are identical,
# and nginx takes the client IP from X-Forwarded-For only behind a trusted proxy.
# Runs in the nginx images the API images are built on (only Docker is needed).
#
#   bin/dev/test-nginx-real-ip.sh

set -euo pipefail

cd "$(dirname "$0")/../.."

FPM_BASE=infra/docker/nginx-fpm-base/ps-real-ip
CACHE_PURGE=infra/docker/nginx-cache-purge/ps-real-ip

if ! cmp -s "${FPM_BASE}" "${CACHE_PURGE}"; then
    echo "FAIL: ${FPM_BASE} and ${CACHE_PURGE} differ" >&2
    exit 1
fi
echo "ok: ${FPM_BASE} and ${CACHE_PURGE} are identical"

# Runs inside the container: generates the configuration for each TRUSTED_PROXIES value, starts
# nginx with a server answering "<$remote_addr> <$realip_remote_addr>", and calls it from 127.0.0.1.
read -r -d '' IN_CONTAINER <<'SH' || true
set -eu
fail=0

check() { # <TRUSTED_PROXIES> <X-Forwarded-For> <expected "$remote_addr $realip_remote_addr">
    TRUSTED_PROXIES="$1" /ps-real-ip > /etc/nginx/conf.d/00-real-ip.conf 2>/tmp/warn
    nginx -s stop 2>/dev/null || true
    sleep 0.2
    nginx -t -q
    nginx
    if [ -n "$2" ]; then
        got=$(wget -qO- --header "X-Forwarded-For: $2" http://127.0.0.1:8080/)
    else
        got=$(wget -qO- http://127.0.0.1:8080/)
    fi
    if [ "${got}" = "$3" ]; then
        echo "ok:   TRUSTED_PROXIES='$1' XFF='$2' -> ${got}"
    else
        echo "FAIL: TRUSTED_PROXIES='$1' XFF='$2' -> '${got}', expected '$3'"
        cat /etc/nginx/conf.d/00-real-ip.conf
        fail=1
    fi
}

sed -i 's#^error_log .*#error_log /dev/null;#; s#access_log .*#access_log off;#' /etc/nginx/nginx.conf
rm -f /etc/nginx/conf.d/default.conf
cat > /etc/nginx/conf.d/echo.conf <<'NG'
server {
    listen 8080;
    location / { return 200 "$remote_addr $realip_remote_addr"; }
}
NG

# Not set: the address of the connection, X-Forwarded-For ignored
check ''                      '203.0.113.7'               '127.0.0.1 127.0.0.1'
# Trusted proxy: the client IP it adds (last entry), not an entry forged by the client
check '127.0.0.1'             '203.0.113.7'               '203.0.113.7 127.0.0.1'
check '127.0.0.1'             '198.51.100.66, 203.0.113.7' '203.0.113.7 127.0.0.1'
# Chain of trusted proxies: walked from the right
check '127.0.0.1,10.0.0.0/8'  '203.0.113.7, 10.1.2.3'     '203.0.113.7 127.0.0.1'
# Untrusted connection: X-Forwarded-For ignored
check '10.230.255.254'        '203.0.113.7'               '127.0.0.1 127.0.0.1'
# REMOTE_ADDR (default of the Helm chart): the entry added by the direct peer
check '127.0.0.1,REMOTE_ADDR' '198.51.100.66, 203.0.113.7' '203.0.113.7 127.0.0.1'
# Private ranges (127.0.0.0/8 included)
check 'PRIVATE_SUBNETS'       '203.0.113.7'               '203.0.113.7 127.0.0.1'
# IPv6 entries are valid nginx directives
check '::1,127.0.0.1'         '203.0.113.7'               '203.0.113.7 127.0.0.1'
# No X-Forwarded-For (probes, healthchecks): the address of the connection
check '127.0.0.1'             ''                          '127.0.0.1 127.0.0.1'

# An invalid entry is skipped with a warning, the valid ones are kept, nginx starts
check '127.0.0.1,1.2.3.4;deny all' '203.0.113.7'          '203.0.113.7 127.0.0.1'
if grep -q 'ignored by nginx' /tmp/warn; then
    echo "ok:   invalid entry reported"
else
    echo "FAIL: invalid entry not reported"; fail=1
fi
if grep -q 'deny' /etc/nginx/conf.d/00-real-ip.conf; then
    echo "FAIL: invalid entry written"; fail=1
fi
# A line break in the value cannot inject a directive
check "127.0.0.1
deny all;" '203.0.113.7' '203.0.113.7 127.0.0.1'
if grep -q 'deny' /etc/nginx/conf.d/00-real-ip.conf; then
    echo "FAIL: line break injected a directive"; fail=1
else
    echo "ok:   line break not injected"
fi

exit "${fail}"
SH

status=0
for image in nginx:1.17.10-alpine nginx:1.30.6-alpine3.24; do
    echo "== ${image}"
    docker run --rm -i -v "$(pwd)/${FPM_BASE}:/ps-real-ip:ro" --entrypoint sh "${image}" -c "${IN_CONTAINER}" \
        || status=1
done

exit "${status}"
