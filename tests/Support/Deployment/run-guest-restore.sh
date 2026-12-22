#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/../../.."
version=${1:-8.0.46}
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
export MYSQL_ROOT_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
export DATABASE_URL="mysql://dev004_sandbox:${DEV004_MYSQL_PASSWORD}@localhost/dev004_sandbox?unix_socket=${DEV004_MYSQL_SOCKET}&timezone=UTC"
export GUEST03_WORK="$sandbox/capture"
mkdir -m 700 "$GUEST03_WORK"
docker run --rm -d --name "$container" --network none --tmpfs /var/lib/mysql:rw,size=512m \
  --env MYSQL_ROOT_PASSWORD --env MYSQL_DATABASE=dev004_sandbox --env MYSQL_USER=dev004_sandbox \
  --env MYSQL_PASSWORD="$DEV004_MYSQL_PASSWORD" --mount "type=bind,src=$sandbox/socket,dst=/guest03" \
  "mysql:$version" --skip-networking --skip-log-bin --default-time-zone=+00:00 --mysqlx=OFF --socket=/guest03/mysql.sock >/dev/null
for ((attempt = 0; attempt < 60; attempt++)); do
  if docker exec "$container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] && mysqladmin --no-defaults --socket=/guest03/mysql.sock ping' >/dev/null 2>&1; then break; fi
  sleep 1
done
test "$attempt" -lt 60
# Change only the disposable socket-only server.
printf "CREATE DATABASE \`heibon-salaryman_workbooks\`; CREATE DATABASE \`heibon-salaryman_workbooks_stg\`; CREATE DATABASE \`heibon-salaryman_workbooks_rst\`; CREATE USER 'heibon-salaryman_workbooks_rst'@'%%' IDENTIFIED BY '%s'; GRANT ALL PRIVILEGES ON \`heibon-salaryman_workbooks_rst\`.* TO 'heibon-salaryman_workbooks_rst'@'%%';\n" "$GUEST03_RESTORE_PASSWORD" |
  docker exec -i "$container" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -S /guest03/mysql.sock -uroot'
restore_mysql() {
  docker exec --env GUEST03_RESTORE_PASSWORD "$container" sh -c '
    export MYSQL_PWD="$GUEST03_RESTORE_PASSWORD"
    exec mysql --no-defaults -S /guest03/mysql.sock -u heibon-salaryman_workbooks_rst --batch --skip-column-names "$@"
  ' sh "$@"
}
restore_db=heibon-salaryman_workbooks_rst
test "$(restore_mysql "$restore_db" -e 'SELECT @@GLOBAL.partial_revokes')" = 0
test "$(restore_mysql "$restore_db" -e 'SELECT CURRENT_USER()')" = "$restore_db@%"
visible=$(restore_mysql "$restore_db" -e 'SHOW DATABASES' | LC_ALL=C sort)
case "$visible" in
  "$restore_db"$'\n'information_schema | "$restore_db"$'\n'information_schema$'\n'performance_schema) ;;
  *) echo 'Restore identity can see unexpected databases.' >&2; exit 1 ;;
esac
restore_mysql "$restore_db" -e 'SHOW GRANTS' > "$GUEST03_WORK/shared-grants.txt"
for database in heibon-salaryman_workbooks heibon-salaryman_workbooks_stg; do
  if restore_mysql "$database" -e 'SELECT DATABASE()' > "$sandbox/access.log" 2>&1 || ! grep -qF 'ERROR 1044' "$sandbox/access.log"; then
    echo "Restore identity must be denied access to $database." >&2
    exit 1
  fi
done
dump_guest() {
  docker exec "$container" sh -ec '
  export MYSQL_PWD="$MYSQL_PASSWORD"
  dump() { mysqldump -S /guest03/mysql.sock -u dev004_sandbox --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-lock-tables --compact --skip-triggers --hex-blob --skip-add-drop-table --skip-extended-insert --skip-disable-keys --skip-add-locks "$@"; }
  dump --no-data dev004_sandbox admin_sessions member_sessions
  dump --ignore-table=dev004_sandbox.admin_sessions --ignore-table=dev004_sandbox.member_sessions dev004_sandbox
'
}
for generation in 16 17 18 19 20 21 22 23 24; do
  if [[ "$generation" == 18 ]]; then
    php tests/Support/Deployment/guest-restore.php capture
  else
    php tests/Support/Deployment/guest-restore.php migrate-source "$generation"
  fi
  dump_guest > "$GUEST03_WORK/database-$generation.sql"
  php tests/Support/Deployment/guest-restore.php verify-legacy "$generation"
  printf 'DROP DATABASE `%s`; CREATE DATABASE `%s`;
' "$restore_db" "$restore_db" |
    docker exec -i "$container" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -S /guest03/mysql.sock -uroot'
done
php tests/Support/Deployment/guest-restore.php prepare-current
dump_guest > "$GUEST03_WORK/database.sql"
export RESTIC_PASSWORD_FILE="$sandbox/restic-password"
openssl rand -hex 32 > "$RESTIC_PASSWORD_FILE"
"$restic" --no-cache -r "$sandbox/repo" init >/dev/null
export GUEST03_READBACK="$sandbox/readback"
(
  cd "$GUEST03_WORK"
  printf 'database.sql\000media.json\000public/fixture.png\000policies/%s\000' "$(basename policies/*.txt)" > paths
  printf '%s\000' media/material-images/* >> paths
  time "$restic" --no-cache -r "$sandbox/repo" backup --files-from-raw paths >/dev/null
  time "$restic" --no-cache -r "$sandbox/repo" restore latest --verify --target "$GUEST03_READBACK"
)
time php tests/Support/Deployment/guest-restore.php restore
