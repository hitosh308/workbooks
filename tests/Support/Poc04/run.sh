#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../../.."
poc04_php="${POC04_PHP:-php}"
"$poc04_php" -r '
    if (!extension_loaded("pdo_mysql") || !extension_loaded("pdo_sqlite")) {
        fwrite(STDERR, "Enable pdo_mysql and pdo_sqlite for the PoC and CakePHP test bootstrap.\n");
        exit(1);
    }
'
if [[ ! -f vendor/autoload.php ]]; then
    echo 'Install the existing Composer dependencies before running PHPUnit.' >&2
    exit 1
fi

POC04_MYSQL_PASSWORD=$("$poc04_php" -r 'echo bin2hex(random_bytes(20));')
poc04_container=$(docker run -d --publish 127.0.0.1::3306 \
    --env "MYSQL_ROOT_PASSWORD=$POC04_MYSQL_PASSWORD" mysql:8.4.13)
trap 'docker rm -f -v "$poc04_container" >/dev/null' EXIT
poc04_endpoint=$(docker port "$poc04_container" 3306/tcp)
POC04_MYSQL_PORT=${poc04_endpoint##*:}
export POC04_MYSQL_PORT POC04_MYSQL_PASSWORD
poc04_ready=0
for ((attempt = 0; attempt < 90; attempt++)); do
    if "$poc04_php" -r '
        require "vendor/autoload.php";
        try {
            App\Test\Support\Poc04\Connection::open()->query("SELECT 1");
        } catch (PDOException) {
            exit(1);
        }
    '; then
        poc04_ready=1
        break
    fi
    if [[ $(docker inspect --format '{{.State.Running}}' "$poc04_container") != true ]]; then
        break
    fi
    sleep 1
done
if [[ "$poc04_ready" != 1 ]]; then
    docker logs --tail 40 "$poc04_container" >&2 || true
    echo 'BLOCKED: the disposable MySQL server did not become ready.' >&2
    exit 1
fi

export DATABASE_URL=sqlite:///:memory: DATABASE_TEST_URL=sqlite:///:memory:
"$poc04_php" vendor/bin/phpunit "$@"
