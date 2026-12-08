#!/usr/bin/env bash
# Rehearse production-style deployment with a disposable native MySQL and Apache.
set -euo pipefail
umask 077
cd "$(dirname "$0")/../../.."
: "${WORKBOOKS_MYSQL_ROOT:?Use bin/codex-dev exec}"
: "${DEPLOY_TEST_HTTPD:?Path to Apache with matching PHP}" "${DEPLOY_TEST_MODULES:?Apache module directory}"
export GUEST03_RESTIC=$(command -v "${GUEST03_RESTIC:-restic}")
test -x "$GUEST03_RESTIC"
command -v rsync >/dev/null
sandbox=$(mktemp -d /tmp/guest03-live.XXXXXXXX)
source tests/Support/native-mysql.sh
cleanup() {
    stop_native_mysql
    rm -rf -- "$sandbox"
}
trap cleanup EXIT
export GUEST03_DEPLOY_SANDBOX="$sandbox"
export DEV004_MYSQL_SOCKET="$sandbox/mysql.sock"
export DEV004_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
export GUEST03_RESTORE_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
export GUEST03_DB_PORT=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
start_native_mysql "$sandbox" 8.4.13 +00:00 "$GUEST03_DB_PORT" guest03_live guest03_live guest-deploy
printf "CREATE DATABASE guest03_restore; CREATE USER 'guest03_restore'@'localhost' IDENTIFIED BY '%s'; GRANT ALL ON \`guest03\\_restore\`.* TO 'guest03_restore'@'localhost';\n" "$GUEST03_RESTORE_PASSWORD" |
    "$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql" --defaults-file="$sandbox/admin.cnf"
python3 -B tests/Support/Deployment/guest_deploy.py
