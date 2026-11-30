#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../../.."
umask 077

php_bin=${POC07_PHP:-php}
"$php_bin" -r 'exit(extension_loaded("pdo_mysql") && extension_loaded("pcntl") && extension_loaded("posix") ? 0 : 1);'
run_dir=$(mktemp -d /tmp/dev002-poc07.XXXXXXXX)
mkdir -m 0700 "$run_dir/socket"
container=
cleanup() {
    if [[ -n "$container" ]]; then
        docker exec "$container" chmod 0777 /poc07 >/dev/null 2>&1 || true
        docker rm -f "$container" >/dev/null
    fi
    rm -rf "$run_dir"
}
trap cleanup EXIT

container=$(docker run --rm -d --network none --tmpfs /var/lib/mysql:rw,size=512m \
    -e MYSQL_ALLOW_EMPTY_PASSWORD=yes --mount "type=bind,src=$run_dir/socket,dst=/poc07" \
    mysql:8.4 --skip-networking --mysqlx=OFF --socket=/poc07/mysql.sock)
[[ $(docker inspect -f '{{.HostConfig.NetworkMode}}' "$container") = none ]]
ready=no
for ((attempt = 0; attempt < 60; attempt++)); do
    # PID 1 is mysqld only after the temporary initialization server has stopped.
    if docker exec "$container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] &&
        mysqladmin --no-defaults --socket=/poc07/mysql.sock -uroot ping' >/dev/null 2>&1; then
        ready=yes
        break
    fi
    sleep 1
done
if [[ $ready != yes ]]; then
    docker logs "$container" >&2
    exit 1
fi
docker exec "$container" chmod 0777 /poc07
export POC07_TEST_CONTAINER=$container
export POC07_TEST_SOCKET=$run_dir/socket/mysql.sock
export POC07_TEST_ROOT=$run_dir
export PATH="$(dirname "$(command -v "$php_bin")"):$PATH"
docker exec "$container" mysql --no-defaults --socket=/poc07/mysql.sock -uroot -Nse \
    'SELECT VERSION(), @@skip_networking, @@port'
"$php_bin" vendor/bin/phpunit --stderr tests/TestCase/Poc07 "$@"
