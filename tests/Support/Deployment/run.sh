#!/usr/bin/env bash
# Run with bin/codex-dev exec and local prefork Apache/mod_php matching the CLI.
set -euo pipefail
umask 077
root=$(pwd -P)
: "${WORKBOOKS_MYSQL_ROOT:?Use bin/codex-dev exec}" "${DEPLOY_TEST_HTTPD:?Path to apache2}" "${DEPLOY_TEST_MODULES:?Apache module directory}"
sandbox=$(mktemp -d /tmp/deploy-test.XXXXXXXX)
httpd_pid=
source tests/Support/native-mysql.sh
cleanup() {
    if [[ -n "$httpd_pid" ]]; then
        kill "$httpd_pid" 2>/dev/null || true
        wait "$httpd_pid" 2>/dev/null || true
    fi
    stop_native_mysql
    rm -rf -- "$sandbox"
}
trap cleanup EXIT
mode=${DEPLOY_TEST_MODE:-}
site=workbooks
host=deploy.test
database=dev004_sandbox
if [[ "$mode" == staging ]]; then
    site=staging.workbooks
    host=staging-shikakumo.heibon-salaryman.com
    database=heibon-salaryman_workbooks_stg
fi
checkout="$sandbox/$site"
public="$sandbox/www/$site"
private="$sandbox/.$site-private"
mkdir "$sandbox/socket" "$sandbox/www" "$public" "$sandbox/tools"
export DEV004_MYSQL_SOCKET="$sandbox/socket/mysql.sock"
DEV004_MYSQL_PASSWORD=$(openssl rand -hex 24)
free_port() {
    python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])'
}
db_port=
if [[ "$mode" == bootstrap ]]; then
    db_port=$(free_port)
fi
start_native_mysql "$sandbox" "${DEPLOY_TEST_MYSQL_VERSION:-8.4.13}" "${DEPLOY_TEST_MYSQL_ZONE:-+00:00}" "$db_port" "$database"
export DEPLOY_TEST_DSN="mysql://dev004_sandbox:$DEV004_MYSQL_PASSWORD@localhost/$database?unix_socket=$DEV004_MYSQL_SOCKET&timezone=UTC"
if [[ -n "$db_port" ]]; then
    export DEPLOY_TEST_DB_PORT="$db_port" DEPLOY_TEST_CLIENT="$native_mysql_client"
    export DEPLOY_TEST_DSN="mysql://dev004_sandbox:$DEV004_MYSQL_PASSWORD@127.0.0.1:$db_port/dev004_sandbox?timezone=UTC"
fi
export DEPLOY_TEST_UUID
DEPLOY_TEST_UUID=$("$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql" --defaults-file="$native_mysql_client" -NBe 'SELECT @@server_uuid')
if [[ ${DEPLOY_TEST_MYSQL_ZONE:-} == SYSTEM ]]; then
    "$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql" --defaults-file="$native_mysql_client" \
        -NBe 'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())' | grep -Fxq 32400
fi
git clone -q --no-local --single-branch "$root" "$checkout"
cd "$checkout"
git switch -q -C main
git update-ref refs/remotes/origin/main HEAD
mkdir -p logs tmp/cache/models tmp/cache/persistent tmp/sessions
cp -R "$root/vendor" vendor
mkdir -p "$private/backups"
"$WORKBOOKS_MYSQL_ROOT/usr/bin/mysqldump" --defaults-file="$native_mysql_client" --no-tablespaces \
    --set-gtid-purged=OFF "$database" >"$private/backups/fixture.sql"

port=$(free_port)
export DEPLOY_TEST_ORIGIN="https://$host:$port"
export CURL_CA_BUNDLE="$sandbox/cert.pem"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$host" -addext "subjectAltName=DNS:$host" \
    -keyout "$sandbox/key.pem" -out "$CURL_CA_BUNDLE" 2>/dev/null
touch "$sandbox/window"
fences=$(cat <<CONF
<Directory "$public">
  Options FollowSymLinks
  AllowOverride All
  Require local
</Directory>
RewriteEngine On
RewriteCond "$sandbox/closed" -f
RewriteRule ^ - [R=503,L]
RewriteCond "$sandbox/window" -f
RewriteCond %{REQUEST_METHOD} !^(GET|HEAD)$
RewriteRule ^ - [R=503,L]
Header always set Cache-Control "no-store"
CONF
)
if [[ "$mode" == bootstrap ]]; then
    # Model a frontend forwarding a non-local client and a shared parent .htaccess.
    fences=$(cat <<CONF
LoadModule remoteip_module "$DEPLOY_TEST_MODULES/mod_remoteip.so"
RemoteIPHeader X-Deployment-Test-Client
RemoteIPInternalProxy 127.0.0.1
<Directory "$sandbox/www">
  Options FollowSymLinks
  AllowOverride All
  Require all granted
</Directory>
CONF
    )
    cat >"$sandbox/www/.htaccess" <<CONF
RewriteEngine On
RewriteOptions InheritDownBefore
RewriteCond %{DOCUMENT_ROOT} =$public
RewriteCond "$sandbox/closed" -f
RewriteRule ^ - [R=503,END]
Header always set Cache-Control "no-store" "expr=-f '$sandbox/closed'"
CONF
fi
cat >"$sandbox/httpd.conf" <<CONF
ServerRoot "$sandbox"
ServerName $host
KeepAlive Off
Timeout 5
StartServers 3
MinSpareServers 2
MaxSpareServers 4
MaxRequestWorkers 8
Listen 127.0.0.1:$port
Listen 127.0.0.2:$port
PidFile "$sandbox/httpd.pid"
ErrorLog "$sandbox/apache.log"
LoadModule mpm_prefork_module "$DEPLOY_TEST_MODULES/mod_mpm_prefork.so"
LoadModule authz_core_module "$DEPLOY_TEST_MODULES/mod_authz_core.so"
LoadModule authz_host_module "$DEPLOY_TEST_MODULES/mod_authz_host.so"
LoadModule ssl_module "$DEPLOY_TEST_MODULES/mod_ssl.so"
LoadModule dir_module "$DEPLOY_TEST_MODULES/mod_dir.so"
LoadModule mime_module "$DEPLOY_TEST_MODULES/mod_mime.so"
LoadModule rewrite_module "$DEPLOY_TEST_MODULES/mod_rewrite.so"
LoadModule headers_module "$DEPLOY_TEST_MODULES/mod_headers.so"
LoadModule php_module "${DEPLOY_TEST_PHP_MODULE:-$DEPLOY_TEST_MODULES/libphp8.4.so}"
php_value session.save_path "$checkout/tmp/sessions"
TypesConfig /etc/mime.types
DocumentRoot "$public"
SSLEngine On
SSLCertificateFile "$CURL_CA_BUNDLE"
SSLCertificateKeyFile "$sandbox/key.pem"
<FilesMatch "^(index|legacy-probe)\.php$">
  SetHandler application/x-httpd-php
</FilesMatch>
$fences
Header always set Content-Security-Policy "default-src 'self'; style-src 'self'; object-src 'none'"
CONF
# Start with neither DB credentials nor signing keys exported to Apache.
setsid env -u DEV004_MYSQL_SOCKET -u DEPLOY_TEST_DSN -u DEPLOY_TEST_UUID "$DEPLOY_TEST_HTTPD" -DFOREGROUND -f "$sandbox/httpd.conf" &
httpd_pid=$!
for attempt in {1..50}; do
    curl -q -s --noproxy '*' --resolve "$host:$port:127.0.0.1" "$DEPLOY_TEST_ORIGIN/" -o /dev/null && break
    kill -0 "$httpd_pid" || { echo 'Apache startup failed'; exit 1; }
    sleep .1
done
export COMPOSER_DISABLE_NETWORK=1
python3 "$root/tests/Support/Deployment/verify.py"
