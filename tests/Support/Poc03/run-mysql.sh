#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../../.."
umask 077

php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'
run_dir=$(mktemp -d /tmp/poc03-ci.XXXXXXXX)
mkdir "$run_dir/socket"
container=
cleanup() {
    if [[ -n "$container" ]]; then
        docker rm -f "$container" >/dev/null
    fi
    rm -rf "$run_dir"
}
trap cleanup EXIT

export POC03_MYSQL_PASSWORD
POC03_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
container=$(docker run --rm -d --network none --tmpfs /var/lib/mysql:rw,size=512m \
    --env MYSQL_ALLOW_EMPTY_PASSWORD=yes --env MYSQL_DATABASE=poc03_sandbox \
    --env MYSQL_USER=poc03_sandbox --env MYSQL_PASSWORD="$POC03_MYSQL_PASSWORD" \
    --mount "type=bind,src=$run_dir/socket,dst=/poc03" \
    mysql:8.4.13 --skip-networking --mysqlx=OFF --socket=/poc03/mysql.sock)

ready=no
for ((attempt = 0; attempt < 60; attempt++)); do
    if docker exec "$container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] &&
        mysqladmin --no-defaults --socket=/poc03/mysql.sock -uroot ping' >/dev/null 2>&1; then
        ready=yes
        break
    fi
    sleep 1
done
if [[ $ready != yes ]]; then
    echo 'BLOCKED: the disposable MySQL server did not become ready.' >&2
    exit 1
fi

docker exec -i "$container" mysql --no-defaults --socket=/poc03/mysql.sock -uroot \
    poc03_sandbox < tests/Support/Poc03/schema.sql
docker exec "$container" chmod 0777 /poc03
export APP_ENV=poc03-isolated POC03_ENABLED=1 POC03_TEST_MYSQL=1
export POC03_MYSQL_SOCKET="$run_dir/socket/mysql.sock"
php vendor/bin/phpunit tests/TestCase/Poc03 --fail-on-skipped "$@"
