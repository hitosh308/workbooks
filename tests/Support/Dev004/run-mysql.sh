#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../../.."
umask 077

if ! php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'; then
    echo 'DEV-004 tests require the pdo_mysql extension.' >&2
    exit 1
fi
# Foundation advances to the forward-only catalog schema. Both test groups
# start on an empty server so the other suites can still exercise old versions.
database_suites=(--group=dev004-foundation --exclude-group=dev004-foundation)

# OPT-001 runs the physical database suite with a fresh native MySQL. The
# default runner also exercises backup media and separate Docker restore targets.
if [[ "${DEV004_DB_ONLY:-0}" == 1 ]]; then
    : "${WORKBOOKS_MYSQL_ROOT:?Run bin/codex-dev setup and invoke this runner through bin/codex-dev exec}"
    if [[ "${STEP5_MEDIA_ONLY:-0}" == 1 ]]; then
        echo 'DEV004_DB_ONLY and STEP5_MEDIA_ONLY select different suites.' >&2
        exit 1
    fi
    source tests/Support/native-mysql.sh
    run_dir=
    trap 'stop_native_mysql; if [[ -n "$run_dir" ]]; then rm -rf -- "$run_dir"; fi' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    export APP_ENV=dev004-isolated DEV004_MYSQL_SOCKET DEV004_MYSQL_PASSWORD
    DEV004_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
    for suite in "${database_suites[@]}"; do
        run_dir=$(mktemp -d /tmp/dev004-ci.XXXXXXXX)
        mkdir "$run_dir/socket"
        DEV004_MYSQL_SOCKET="$run_dir/socket/mysql.sock"
        start_native_mysql "$run_dir"
        php vendor/bin/phpunit tests/TestCase/Database --fail-on-skipped "$suite" "$@"
        stop_native_mysql
        native_mysql_pid=
        rm -rf -- "$run_dir"
        run_dir=
    done
    exit
fi

run_dir=$(mktemp -d /tmp/dev004-ci.XXXXXXXX)
mkdir "$run_dir/socket"
chmod 0777 "$run_dir/socket"
container=
backup_ram=
cleanup() {
    local marker
    for marker in "$run_dir"/restore-id-*; do
        if [[ -s "$marker" ]]; then
            docker rm -f "$(cat "$marker")" >/dev/null
        fi
    done
    if [[ -n "$container" ]]; then
        docker rm -f "$container" >/dev/null
    fi
    if [[ -n "$backup_ram" ]]; then
        rm -rf "$backup_ram"
    fi
    rm -rf "$run_dir"
}
trap cleanup EXIT

export DEV004_MYSQL_PASSWORD
DEV004_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
start_source_mysql() {
    docker run --rm -d --network none --tmpfs /var/lib/mysql:rw,size=512m \
        --env MYSQL_RANDOM_ROOT_PASSWORD=yes --env MYSQL_DATABASE=dev004_sandbox \
        --env MYSQL_USER=dev004_sandbox --env MYSQL_PASSWORD="$DEV004_MYSQL_PASSWORD" \
        --mount "type=bind,src=$run_dir/socket,dst=/dev004" \
        mysql:8.4.13 --skip-networking --mysqlx=OFF --socket=/dev004/mysql.sock
}
wait_source_mysql() {
    local attempt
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
}

export APP_ENV=dev004-isolated DEV004_MYSQL_SOCKET="$run_dir/socket/mysql.sock"
if [[ "${STEP5_MEDIA_ONLY:-0}" != 1 ]]; then
    for suite in "${database_suites[@]}"; do
        container=$(start_source_mysql)
        wait_source_mysql
        php vendor/bin/phpunit tests/TestCase/Database --fail-on-skipped "$suite"
        docker rm -f "$container" >/dev/null
        container=
        rm -f -- "$run_dir/socket/mysql.sock" "$run_dir/socket/mysql.sock.lock"
    done
fi

# Use a fresh server so the database test fixtures never become restore evidence.
container=$(start_source_mysql)
wait_source_mysql
backup_ram=$(mktemp -d /dev/shm/dev004-step5.XXXXXXXX)
mkdir "$run_dir/backup-bin" "$run_dir/backup-fixtures"
cat >"$run_dir/backup-bin/mysqldump" <<DUMP
#!/usr/bin/env bash
set -euo pipefail
args=()
target="$container"
for arg in "\$@"; do
    case "\$arg" in
        --socket=$run_dir/socket/mysql.sock) args+=(--socket=/dev004/mysql.sock) ;;
        --socket=$run_dir/restore-*/mysql.sock)
            marker="\${arg#--socket=}"
            marker="\${marker%/mysql.sock}"
            target=\$(cat "$run_dir/restore-id-\${marker##*/restore-}")
            args+=(--socket=/restore/mysql.sock)
            ;;
        --socket=*) exit 1 ;;
        *) args+=("\$arg") ;;
    esac
done
exec docker --host "${DOCKER_HOST:-$(docker context inspect --format '{{.Endpoints.docker.Host}}')}" exec --env MYSQL_PWD "\$target" mysqldump "\${args[@]}"
DUMP
chmod 700 "$run_dir/backup-bin/mysqldump"
export PATH="$run_dir/backup-bin:$PATH"
export DATABASE_URL="mysql://dev004_sandbox:${DEV004_MYSQL_PASSWORD}@localhost/dev004_sandbox?unix_socket=${DEV004_MYSQL_SOCKET}&timezone=UTC"
export WITHDRAWAL_RESTORE_PASSWORD
WITHDRAWAL_RESTORE_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
printf '%s\n' "RENAME USER 'restore_sandbox'@'%' TO 'restore_sandbox'@'localhost';" >"$run_dir/restore-user.sql"
chmod 0644 "$run_dir/restore-user.sql"
cat >"$run_dir/start-restore-target" <<'RESTORE'
#!/usr/bin/env bash
set -euo pipefail
run_dir=$1
phase=$2
if [[ -s "$run_dir/restore-container" && "${3:-}" != keep-source ]]; then
    previous=$(cat "$run_dir/restore-container")
    docker rm -f "$(cat "$previous")" >/dev/null
    rm "$previous" "$run_dir/restore-container"
fi
mkdir "$run_dir/restore-$phase"
chmod 0777 "$run_dir/restore-$phase"
restore_container=$(docker run --rm -d --network none --tmpfs /var/lib/mysql:rw,size=512m \
    --env MYSQL_RANDOM_ROOT_PASSWORD=yes --env MYSQL_DATABASE=dev004_sandbox \
    --env MYSQL_USER=restore_sandbox --env MYSQL_PASSWORD="$WITHDRAWAL_RESTORE_PASSWORD" \
    --mount "type=bind,src=$run_dir/restore-$phase,dst=/restore" \
    --mount "type=bind,src=$run_dir/restore-user.sql,dst=/docker-entrypoint-initdb.d/restore-user.sql,readonly" \
    mysql:8.4.13 --skip-networking --mysqlx=OFF --event-scheduler=OFF --socket=/restore/mysql.sock \
    --innodb-buffer-pool-size=32M --performance-schema=OFF)
marker="$run_dir/restore-id-$phase"
printf '%s\n' "$restore_container" >"$marker"
printf '%s\n' "$marker" >"$run_dir/restore-container"
for ((attempt = 0; attempt < 90; attempt++)); do
    if docker exec "$restore_container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] &&
        mysqladmin --no-defaults --socket=/restore/mysql.sock ping' >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
if ((attempt == 90)); then
    echo 'The disposable restore MySQL server did not become ready.' >&2
    exit 1
fi
docker exec "$restore_container" chmod 0777 /restore
RESTORE
chmod 700 "$run_dir/start-restore-target"

# The media replay erases Guest sessions, so give it a private application TMP.
# Keep the checkout's existing test sessions and reuse its source and dependencies.
media_app="$run_dir/media-app"
mkdir -p "$media_app/bin" "$media_app/tmp/cache/models" "$media_app/tmp/cache/persistent" "$media_app/logs"
cp -a config "$media_app/config"
cp bin/cake.php bin/isolated-http.php "$media_app/bin/"
cp -a webroot "$media_app/webroot"
for directory in vendor src tests templates resources plugins; do
    ln -s "$PWD/$directory" "$media_app/$directory"
done
(
    cd "$media_app"
    php tests/Support/Deletion/backup-media-mysql.php "$run_dir/backup-fixtures" "$backup_ram" "$run_dir"
)
