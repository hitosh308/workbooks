#!/usr/bin/env bash
# Run with bin/codex-dev exec and local prefork Apache/mod_php matching the CLI.
set -euo pipefail
umask 077
root=$(pwd -P)
: "${WORKBOOKS_MYSQL_ROOT:?Use bin/codex-dev exec}"
sandbox=$(mktemp -d /tmp/deploy-test.XXXXXXXX)
httpd_pid=
nginx_pid=
source tests/Support/native-mysql.sh
cleanup() {
    if [[ -n "$nginx_pid" ]]; then
        kill "$nginx_pid" 2>/dev/null || true
        wait "$nginx_pid" 2>/dev/null || true
    fi
    if [[ -n "$httpd_pid" ]]; then
        kill "$httpd_pid" 2>/dev/null || true
        wait "$httpd_pid" 2>/dev/null || true
    fi
    stop_native_mysql
    rm -rf -- "$sandbox"
}
trap cleanup EXIT
mode=${DEPLOY_TEST_MODE:-}
db_scope=${DEPLOY_TEST_DB_SCOPE:-strict}
if [[ "$mode" == staging-archive ]]; then
    db_scope=shared
else
    : "${DEPLOY_TEST_HTTPD:?Path to apache2}" "${DEPLOY_TEST_MODULES:?Apache module directory}"
fi
site=workbooks
host=deploy.test
database=dev004_sandbox
db_user=dev004_sandbox
if [[ "$mode" == staging || "$mode" == staging-archive ]]; then
    site=staging.workbooks
    host=staging-shikakumo.heibon-salaryman.com
    database=heibon-salaryman_workbooks_stg
    db_user=workbooks_stage_fixture
fi
if [[ "$mode" == staging ]]; then
    : "${DEPLOY_TEST_NGINX:?Path to nginx for staging proxy tests}"
fi
if [[ "$db_scope" == shared ]]; then
    [[ "$mode" == staging || "$mode" == staging-archive ]] || exit 1
    db_user=$database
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
if [[ "$mode" == bootstrap || "$db_scope" == shared ]]; then
    db_port=$(free_port)
fi
start_native_mysql "$sandbox" "${DEPLOY_TEST_MYSQL_VERSION:-8.4.13}" "${DEPLOY_TEST_MYSQL_ZONE:-+00:00}" \
    "$db_port" "$database" "$db_user" "$db_scope"
export DEPLOY_TEST_DSN="mysql://$db_user:$DEV004_MYSQL_PASSWORD@localhost/$database?unix_socket=$DEV004_MYSQL_SOCKET&timezone=UTC"
if [[ "$mode" == staging || "$mode" == staging-archive ]]; then
    mysql="$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql"
    excluded_databases=(heibon-salaryman_workbooks)
    if [[ "$db_scope" == shared ]]; then
        excluded_databases+=(heibon-salaryman_workbooks_rst)
    fi
    for excluded in "${excluded_databases[@]}"; do
        if "$mysql" --defaults-file="$native_mysql_client" -NBe 'SELECT DATABASE()' "$excluded" \
            >"$sandbox/grant-test.log" 2>&1 || ! grep -Fq 'ERROR 1044' "$sandbox/grant-test.log"; then
            echo "The staging account must be denied access to $excluded."
            exit 1
        fi
    done
fi
if [[ -n "$db_port" ]]; then
    export DEPLOY_TEST_DB_PORT="$db_port" DEPLOY_TEST_CLIENT="$native_mysql_client"
    export DEPLOY_TEST_DSN="mysql://$db_user:$DEV004_MYSQL_PASSWORD@127.0.0.1:$db_port/$database?timezone=UTC"
fi
export DEPLOY_TEST_UUID
DEPLOY_TEST_UUID=$("$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql" --defaults-file="$native_mysql_client" -NBe 'SELECT @@server_uuid')
if [[ ${DEPLOY_TEST_MYSQL_ZONE:-} == SYSTEM ]]; then
    "$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql" --defaults-file="$native_mysql_client" \
        -NBe 'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())' | grep -Fxq 32400
fi
if [[ "$mode" == staging-archive ]]; then
    python3 "$root/tests/Support/Deployment/staging_archive.py" "$root" "$sandbox"
    exit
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
listeners=$(printf 'Listen 127.0.0.1:%s\nListen 127.0.0.2:%s' "$port" "$port")
tls=$(cat <<CONF
SSLEngine On
SSLCertificateFile "$CURL_CA_BUNDLE"
SSLCertificateKeyFile "$sandbox/key.pem"
CONF
)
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
if [[ "$mode" == staging ]]; then
    backend_tls=$(free_port)
    backend_http=$(free_port)
    http_port=$(free_port)
    export DEPLOY_TEST_HTTP_PORT="$http_port"
    listeners=$(printf 'Listen 127.0.0.1:%s\nListen 127.0.0.1:%s' "$backend_tls" "$backend_http")
    tls=
    touch "$private/write-window"
    sed "s#/home/heibon-salaryman#$sandbox#g" deployment/staging-window.template >"$sandbox/www/.htaccess"
    fences=$(cat <<CONF
LoadModule remoteip_module "$DEPLOY_TEST_MODULES/mod_remoteip.so"
LoadModule setenvif_module "$DEPLOY_TEST_MODULES/mod_setenvif.so"
LoadModule authn_core_module "$DEPLOY_TEST_MODULES/mod_authn_core.so"
LoadModule authn_file_module "$DEPLOY_TEST_MODULES/mod_authn_file.so"
LoadModule auth_basic_module "$DEPLOY_TEST_MODULES/mod_auth_basic.so"
LoadModule authz_user_module "$DEPLOY_TEST_MODULES/mod_authz_user.so"
RemoteIPHeader X-Deployment-Test-Client
RemoteIPInternalProxy 127.0.0.1
LogLevel warn auth_basic:crit authn_file:crit
<Directory "$sandbox/www">
  Options FollowSymLinks
  AllowOverride All
  Require all granted
</Directory>
<VirtualHost 127.0.0.1:$backend_tls>
  SetEnvIf Request_URI "." HTTPS=on
</VirtualHost>
<VirtualHost 127.0.0.1:$backend_http>
</VirtualHost>
CONF
    )
    cat >"$sandbox/nginx.conf" <<CONF
pid "$sandbox/nginx.pid";
error_log "$sandbox/nginx.log";
events {}
http {
    access_log off;
    client_body_temp_path "$sandbox/client_body";
    proxy_temp_path "$sandbox/proxy_temp";
    fastcgi_temp_path "$sandbox/fastcgi_temp";
    uwsgi_temp_path "$sandbox/uwsgi_temp";
    scgi_temp_path "$sandbox/scgi_temp";
    proxy_set_header Host \$http_host;
    proxy_set_header X-Deployment-Test-Client 192.0.2.31;
    server {
        listen 127.0.0.1:$port ssl;
        listen 127.0.0.2:$port ssl;
        ssl_certificate "$CURL_CA_BUNDLE";
        ssl_certificate_key "$sandbox/key.pem";
        location / { proxy_pass http://127.0.0.1:$backend_tls; }
    }
    server {
        listen 127.0.0.1:$http_port;
        location / { proxy_pass http://127.0.0.1:$backend_http; }
    }
}
CONF
fi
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
$listeners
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
$tls
<FilesMatch "^(index|legacy-probe)\.php$">
  SetHandler application/x-httpd-php
</FilesMatch>
$fences
Header always set Content-Security-Policy "default-src 'self'; style-src 'self'; object-src 'none'"
CONF
# Start with neither DB credentials nor signing keys exported to Apache.
setsid env -u DEV004_MYSQL_SOCKET -u DEPLOY_TEST_DSN -u DEPLOY_TEST_UUID "$DEPLOY_TEST_HTTPD" -DFOREGROUND -f "$sandbox/httpd.conf" &
httpd_pid=$!
if [[ "$mode" == staging ]]; then
    setsid "$DEPLOY_TEST_NGINX" -p "$sandbox" -c "$sandbox/nginx.conf" -g 'daemon off; master_process off;' &
    nginx_pid=$!
fi
for attempt in {1..50}; do
    curl -q -s --noproxy '*' --resolve "$host:$port:127.0.0.1" "$DEPLOY_TEST_ORIGIN/" -o /dev/null && break
    kill -0 "$httpd_pid" || { echo 'Apache startup failed'; exit 1; }
    if [[ -n "$nginx_pid" ]]; then
        kill -0 "$nginx_pid" || { echo 'nginx startup failed'; exit 1; }
    fi
    sleep .1
done
export COMPOSER_DISABLE_NETWORK=1
python3 "$root/tests/Support/Deployment/verify.py"
