#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/../../.."
version=${1:-8.4.13}
case "$version" in
    8.0.46|8.4.13) ;;
    *) echo 'Use MySQL 8.0.46 or 8.4.13.' >&2; exit 2 ;;
esac
restic=${GUEST03_RESTIC:-restic}
command -v "$restic" >/dev/null
sandbox=$(mktemp -d "/tmp/guest03-${version}.XXXXXXXX")
container="workbooks-${sandbox##*/}"
cleanup() {
  docker rm -f "$container" >/dev/null 2>&1 || true
  rm -rf -- "$sandbox"
}
trap cleanup EXIT
mkdir -m 777 "$sandbox/socket"
chmod 777 "$sandbox/socket"
chmod 711 "$sandbox"
export APP_ENV=dev004-isolated DEBUG=false
export SECURITY_SALT=$(php -r 'echo bin2hex(random_bytes(32));')
export DEV004_MYSQL_SOCKET="$sandbox/socket/mysql.sock"
export DEV004_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
export GUEST03_RESTORE_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
export DATABASE_URL="mysql://dev004_sandbox:${DEV004_MYSQL_PASSWORD}@localhost/dev004_sandbox?unix_socket=${DEV004_MYSQL_SOCKET}&timezone=UTC"
export GUEST03_WORK="$sandbox/capture"
mkdir -m 700 "$GUEST03_WORK"
docker run --rm -d --name "$container" --network none --tmpfs /var/lib/mysql:rw,size=512m \
  --env MYSQL_ROOT_PASSWORD="$GUEST03_RESTORE_PASSWORD" --env MYSQL_DATABASE=dev004_sandbox --env MYSQL_USER=dev004_sandbox \
  --env MYSQL_PASSWORD="$DEV004_MYSQL_PASSWORD" --mount "type=bind,src=$sandbox/socket,dst=/guest03" \
  "mysql:$version" --skip-networking --skip-log-bin --default-time-zone=+00:00 --mysqlx=OFF --socket=/guest03/mysql.sock >/dev/null
for ((attempt = 0; attempt < 60; attempt++)); do
  if docker exec "$container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] && mysqladmin --no-defaults --socket=/guest03/mysql.sock ping' >/dev/null 2>&1; then break; fi
  sleep 1
done
test "$attempt" -lt 60
# Change only the disposable socket-only server.
printf "CREATE DATABASE guest03_restore; CREATE USER 'guest03_restore'@'localhost' IDENTIFIED BY '%s'; GRANT ALL ON guest03_restore.* TO 'guest03_restore'@'localhost';\n" "$GUEST03_RESTORE_PASSWORD" |
  docker exec -i "$container" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -S /guest03/mysql.sock -uroot'
php tests/Support/Deployment/guest-restore.php capture
docker exec "$container" sh -ec '
  export MYSQL_PWD="$MYSQL_PASSWORD"
  dump() { mysqldump -S /guest03/mysql.sock -u dev004_sandbox --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-lock-tables --compact --skip-triggers --hex-blob --skip-add-drop-table --skip-extended-insert --skip-disable-keys --skip-add-locks "$@"; }
  dump --no-data dev004_sandbox admin_sessions member_sessions
  dump --ignore-table=dev004_sandbox.admin_sessions --ignore-table=dev004_sandbox.member_sessions dev004_sandbox
' > "$GUEST03_WORK/database.sql"
export RESTIC_PASSWORD_FILE="$sandbox/restic-password"
openssl rand -hex 32 > "$RESTIC_PASSWORD_FILE"
"$restic" --no-cache -r "$sandbox/repo" init >/dev/null
export GUEST03_READBACK="$sandbox/readback"
(
  cd "$GUEST03_WORK"
  printf 'database.sql\000media.json\000public/fixture.png\000policies/%s\000' "$(basename policies/*.txt)" > paths
  time "$restic" --no-cache -r "$sandbox/repo" backup --files-from-raw paths >/dev/null
  time "$restic" --no-cache -r "$sandbox/repo" restore latest --verify --target "$GUEST03_READBACK"
)
mkdir "$GUEST03_READBACK/media"
time php tests/Support/Deployment/guest-restore.php restore
