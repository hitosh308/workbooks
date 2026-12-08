# Sourced by isolated runners. The caller owns the private run directory and EXIT trap.
stop_native_mysql() {
    if [[ -n "${native_mysql_pid:-}" ]]; then
        kill "$native_mysql_pid" 2>/dev/null || true
        wait "$native_mysql_pid" 2>/dev/null || true
    fi
}

start_native_mysql() {
    local run_dir=$1 expected_version=${2:-8.4.13} zone=${3:-+00:00}
    local tcp_port=${4:-} skip_networking=1
    local database=${5:-dev004_sandbox}
    local db_user=${6:-dev004_sandbox}
    local scope=${7:-strict} account_host=localhost
    [[ "$database" =~ ^[a-z0-9_-]+$ && "$db_user" =~ ^[a-z0-9_-]+$ ]] || return 1
    local grant_scope=$database
    if [[ "$scope" == guest-deploy ]]; then
        [[ "$database" == guest03_live && "$db_user" == "$database" && -n "$tcp_port" ]] || return 1
    fi
    if [[ "$scope" == shared ]]; then
        [[ "$database" == heibon-salaryman_workbooks_stg && "$db_user" == "$database" && -n "$tcp_port" ]] || return 1
        account_host=%
    elif [[ "$database" != dev004_sandbox ]]; then
        grant_scope=${database//_/\\_}
    fi
    local mysql_root=$WORKBOOKS_MYSQL_ROOT version attempt
    # The 8.0 client lacks --no-login-paths. Keep both clients off the user's login file.
    export MYSQL_TEST_LOGIN_FILE="$run_dir/.mylogin.cnf"
    local server="$mysql_root/usr/sbin/mysqld"
    local library_path="$mysql_root/usr/lib64"
    local options=(--no-defaults "--basedir=$mysql_root/usr" "--datadir=$run_dir/data"
        "--lc-messages-dir=$mysql_root/usr/share/mysql-${expected_version%.*}" "--plugin-dir=$mysql_root/usr/lib64/mysql/plugin"
        "--socket=$DEV004_MYSQL_SOCKET" "--pid-file=$run_dir/mysql.pid" "--tmpdir=$run_dir"
        --mysqlx=OFF --skip-log-bin --event-scheduler=OFF "--default-time-zone=$zone"
        --innodb-buffer-pool-size=32M --secure-file-priv=NULL)
    if [[ -n "$tcp_port" ]]; then
        [[ "$tcp_port" =~ ^[0-9]+$ ]] && ((tcp_port > 1024 && tcp_port < 65536)) || return 1
        options+=(--bind-address=127.0.0.1 "--port=$tcp_port")
        skip_networking=0
    else
        options+=(--skip-networking)
    fi

    if ! version=$(LD_LIBRARY_PATH="$library_path" "$server" --no-defaults --version) ||
        [[ "$version" != *"Ver $expected_version for "* ]]; then
        echo "Native tests require the MySQL $expected_version server and libraries." >&2
        return 1
    fi
    if ! LD_LIBRARY_PATH="$library_path" "$server" "${options[@]}" --initialize-insecure >"$run_dir/mysql-init.log" 2>&1; then
        cat "$run_dir/mysql-init.log" >&2
        return 1
    fi

    local root_password
    root_password=$(php -r 'echo bin2hex(random_bytes(20));')
    cat >"$run_dir/accounts.sql" <<SQL
ALTER USER 'root'@'localhost' IDENTIFIED BY '$root_password';
CREATE DATABASE \`$database\`;
CREATE USER '$db_user'@'$account_host' IDENTIFIED BY '$DEV004_MYSQL_PASSWORD';
GRANT ALL PRIVILEGES ON \`$grant_scope\`.* TO '$db_user'@'$account_host';
SQL
    if [[ "$database" != dev004_sandbox ]]; then
        echo 'CREATE DATABASE `heibon-salaryman_workbooks`;' >>"$run_dir/accounts.sql"
    fi
    if [[ "$scope" == shared ]]; then
        echo 'CREATE DATABASE `heibon-salaryman_workbooks_rst`;' >>"$run_dir/accounts.sql"
    fi
    if [[ "$scope" == shared || "$scope" == guest-deploy ]]; then
        cat >"$run_dir/admin.cnf" <<CNF
[client]
user=root
password=$root_password
protocol=socket
socket=$DEV004_MYSQL_SOCKET
CNF
    fi
    native_mysql_client="$run_dir/client.cnf"
    cat >"$native_mysql_client" <<CNF
[client]
user=$db_user
password=$DEV004_MYSQL_PASSWORD
protocol=socket
socket=$DEV004_MYSQL_SOCKET
default-character-set=utf8mb4
CNF

    LD_LIBRARY_PATH="$library_path" "$server" "${options[@]}" "--init-file=$run_dir/accounts.sql" \
        >"$run_dir/mysql.log" 2>&1 &
    native_mysql_pid=$!
    for ((attempt = 0; attempt < 150; attempt++)); do
        if "$mysql_root/usr/bin/mysql" --defaults-file="$native_mysql_client" \
            -NBe "SELECT @@skip_networking, @@GLOBAL.time_zone" "$database" 2>/dev/null |
            grep -Fxq "$skip_networking"$'\t'"$zone"; then
            rm "$run_dir/accounts.sql"
            return 0
        fi
        kill -0 "$native_mysql_pid" 2>/dev/null || break
        sleep 0.2
    done
    echo "The disposable MySQL $expected_version server did not start with the expected listener and time zone ($zone)." >&2
    # The startup SQL contains temporary passwords. Print diagnostics without their values.
    sed -E 's/[a-f0-9]{40}/[redacted]/g' "$run_dir/mysql.log" >&2
    return 1
}
