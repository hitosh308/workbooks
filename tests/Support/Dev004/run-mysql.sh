#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../../.."
umask 077

if ! php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'; then
    echo 'DEV-004 tests require the pdo_mysql extension.' >&2
    exit 1
fi
run_dir=$(mktemp -d /tmp/dev004-ci.XXXXXXXX)
mkdir "$run_dir/socket"
container=
cleanup() {
    if [[ -n "$container" ]]; then
        docker rm -f "$container" >/dev/null
    fi
    rm -rf "$run_dir"
}
trap cleanup EXIT

export DEV004_MYSQL_PASSWORD
DEV004_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
container=$(docker run --rm -d --network none --tmpfs /var/lib/mysql:rw,size=512m \
    --env MYSQL_RANDOM_ROOT_PASSWORD=yes --env MYSQL_DATABASE=dev004_sandbox \
    --env MYSQL_USER=dev004_sandbox --env MYSQL_PASSWORD="$DEV004_MYSQL_PASSWORD" \
    --mount "type=bind,src=$run_dir/socket,dst=/dev004" \
    mysql:8.4.13 --skip-networking --mysqlx=OFF --socket=/dev004/mysql.sock)

for ((attempt = 0; attempt < 60; attempt++)); do
    if docker exec "$container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] &&
        mysqladmin --no-defaults --socket=/dev004/mysql.sock ping' >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
if ((attempt == 60)); then
    echo 'The disposable DEV-004 MySQL server did not become ready.' >&2
    exit 1
fi

docker exec "$container" chmod 0777 /dev004
export APP_ENV=dev004-isolated DEV004_MYSQL_SOCKET="$run_dir/socket/mysql.sock"
php vendor/bin/phpunit tests/TestCase/Database --fail-on-skipped
