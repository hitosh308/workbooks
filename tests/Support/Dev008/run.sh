#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../../.."
umask 077
# CI runs the AUT MySQL suites as separate required steps. The default local
# DEV014_SETTINGS invocation keeps the existing combined regression.
if [[ "${DEV014_BROWSER_ONLY:-0}" == 1 && "${DEV014_SETTINGS:-0}" != 1 ]]; then
    echo "DEV014_BROWSER_ONLY requires DEV014_SETTINGS=1" >&2
    exit 1
fi
if [[ "${GAP011_FINALIZE:-0}" == 1 ]]; then
    export GAP011_DELETE=1 WITHDRAWAL_FINALIZATION=isolated
fi
if [[ "${GAP011_DELETE:-0}" == 1 ]]; then
    export GAP011_ADMISSION=1
fi

php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'
python3 -c 'import playwright'

sandbox=$(mktemp -d /tmp/dev008-ci.XXXXXXXX)
container="workbooks-${sandbox##*/}"
server=
withdrawal_witness=
admission_witness=
cleanup() {
    if [[ -n "$server" ]]; then
        kill -- "-$server" 2>/dev/null || true
    fi
    if [[ -z "$container" ]]; then
        stop_native_mysql
    else
        docker rm -f "$container" >/dev/null 2>&1 || true
    fi
    rm -rf "$sandbox"
    if [[ -n "$admission_witness" ]]; then
        rm -rf "$admission_witness"
    fi
    if [[ -n "$withdrawal_witness" ]]; then
        rm -rf "$withdrawal_witness"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
mkdir -m 700 "$sandbox/socket"
export MEMBER_LOGIN_SESSION_BASE="$sandbox"
mkdir -m 700 "$MEMBER_LOGIN_SESSION_BASE/member-login"

export APP_ENV=dev004-isolated DEBUG=false
# Fixture databases reuse member IDs, so each run needs its own issuance counter keys.
export SECURITY_SALT
SECURITY_SALT=$(php -r 'echo bin2hex(random_bytes(32));')
export DEV004_MYSQL_SOCKET="$sandbox/socket/mysql.sock"
export DEV004_MYSQL_PASSWORD
DEV004_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(20));')
export OPERATION_CONTEXT_ACTIVE_KEY=browser
export OPERATION_CONTEXT_EPOCH OPERATION_CONTEXT_KEYS
OPERATION_CONTEXT_EPOCH=$(php -r 'echo bin2hex(random_bytes(16));')
OPERATION_CONTEXT_KEYS=$(php -r 'echo json_encode(["browser" => bin2hex(random_bytes(32))]);')

export DATABASE_URL="mysql://dev004_sandbox:${DEV004_MYSQL_PASSWORD}@localhost/dev004_sandbox?unix_socket=${DEV004_MYSQL_SOCKET}&timezone=UTC"

if [[ -n "${WORKBOOKS_MYSQL_ROOT:-}" ]]; then
    source tests/Support/native-mysql.sh
    container=
    start_native_mysql "$sandbox"
    export DEV008_NATIVE_MYSQL_CONFIG="$native_mysql_client"
else
    chmod 777 "$sandbox/socket"
    docker run --rm -d --name "$container" --network none --tmpfs /var/lib/mysql:rw,size=512m \
        --env MYSQL_RANDOM_ROOT_PASSWORD=yes --env MYSQL_DATABASE=dev004_sandbox \
        --env MYSQL_USER=dev004_sandbox --env MYSQL_PASSWORD="$DEV004_MYSQL_PASSWORD" \
        --mount "type=bind,src=$sandbox/socket,dst=/dev008" \
        mysql:8.4.13 --skip-networking --skip-log-bin --default-time-zone=+00:00 --mysqlx=OFF --socket=/dev008/mysql.sock >/dev/null
    for ((attempt = 0; attempt < 60; attempt++)); do
        if docker exec "$container" bash -ec '[[ $(cat /proc/1/comm) = mysqld ]] &&
            mysqladmin --no-defaults --socket=/dev008/mysql.sock ping' >/dev/null 2>&1; then
            break
        fi
        sleep 1
    done
    [[ "$attempt" -lt 60 ]]
fi

php -r '
require "vendor/autoload.php";
try {
    require "config/bootstrap.php";
    $connection = Cake\Datasource\ConnectionManager::get("default")->config();
    if ($connection["database"] !== "dev004_sandbox"
        || ($connection["unix_socket"] ?? null) !== getenv("DEV004_MYSQL_SOCKET")
        || $connection["username"] !== "dev004_sandbox") {
        fwrite(STDERR, "The migration requires the runner-owned MySQL socket and database. Check config/app_local.php." . PHP_EOL);
        exit(1);
    }
    $migrations = new Migrations\Migrations();
    if (!$migrations->migrate()) {
        exit(1);
    }
    if (getenv("DEV021_GUEST_RELEASE") === "1") {
        exit(0);
    }
    foreach (["DevelopmentMastersSeed", "DevelopmentCatalogSeed", "DevelopmentPracticeSeed"] as $seed) {
        if (!$migrations->seed(["seed" => $seed])) {
            exit(1);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Isolated migration or seed failed: " . $error::class . PHP_EOL);
    exit(1);
}'

if [[ -n "${REV02_OPENAPI:-}" ]]; then
    if [[ -z "$container" ]]; then
        "$WORKBOOKS_MYSQL_ROOT/usr/bin/mysql" --defaults-file="$native_mysql_client" --no-login-paths \
            --batch dev004_sandbox <docs/rev-02-inventory.sql
    else
        docker exec -i "$container" sh -ec '
            test "$MYSQL_DATABASE" = dev004_sandbox
            MYSQL_PWD="$MYSQL_PASSWORD" mysql --default-character-set=utf8mb4 --batch --protocol=socket \
                -S /dev008/mysql.sock -u "$MYSQL_USER" "$MYSQL_DATABASE"
        ' <docs/rev-02-inventory.sql
    fi
fi
if [[ "${DEV021_GUEST_RELEASE:-0}" != 1 ]]; then
    php -r '
    require "vendor/autoload.php";
    require "config/bootstrap.php";
    exit((new Migrations\Migrations())->seed(["seed" => "DevelopmentQuestionMetadataSeed"]) ? 0 : 1);
    '
fi

if [[ "${AUT003_SUPPORT:-0}" == 1 ||
    ( "${DEV014_SETTINGS:-0}" == 1 && "${DEV014_BROWSER_ONLY:-0}" != 1 ) ]]; then
    vendor/bin/phpunit tests/Support/Dev008/SupportSnapshotMysqlTest.php --fail-on-skipped --fail-on-empty-test-suite
    if [[ "${AUT003_SUPPORT:-0}" == 1 ]]; then
        vendor/bin/phpunit tests/Support/Dev008/Aut017PublicationMysqlTest.php \
            --filter '::testAut017' --fail-on-skipped --fail-on-empty-test-suite
        exit
    fi
fi

if [[ "${IMP_ADM_002_B:-0}" == 1 ]]; then
    vendor/bin/phpunit tests/Support/Dev008/CatalogImportMysqlTest.php --fail-on-skipped --fail-on-empty-test-suite
    exit
fi

if [[ "${AUT005_REGISTRATION:-0}" == 1 ||
    ( "${DEV014_SETTINGS:-0}" == 1 && "${DEV014_BROWSER_ONLY:-0}" != 1 ) ]]; then
    vendor/bin/phpunit tests/Support/Dev008/AutRegistrationMysqlTest.php --fail-on-skipped --fail-on-empty-test-suite
    if [[ "${AUT005_REGISTRATION:-0}" == 1 ]]; then
        vendor/bin/phpunit tests/Support/Dev008/CatalogImportMysqlTest.php --fail-on-skipped --fail-on-empty-test-suite
        exit
    fi
fi

server_options=()
if [[ "${AUT006_PUBLICATION:-0}" == 1 ]]; then
    export QUALITY_APPROVED_RULES='{"FIXTURE-CERT":{"FIXTURE-EXAM-B":{"version":"ISOLATED-TEST","required_checks":["SCOPE"]}}}'
    AUT006_BROWSER_FIXTURE=1 vendor/bin/phpunit tests/Support/Dev008/AutRegistrationMysqlTest.php \
        --filter testOwnerPublicationUsesOriginalsAndRollsBackTheWholeSet --fail-on-skipped
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/admin-https.php")
fi
if [[ "${GAP007_OPERATIONS:-0}" == 1 ]]; then
    export OPERATION_TEST_SECOND_KEY OPERATION_TEST_RESTORE_EPOCH
    OPERATION_TEST_SECOND_KEY=$(php -r 'echo bin2hex(random_bytes(32));')
    OPERATION_TEST_RESTORE_EPOCH=$(php -r 'echo bin2hex(random_bytes(16));')
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/operation-clock.php")
fi
if [[ -n "${REV02_OPENAPI:-}" ]]; then
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/rev02-fault.php")
fi
if [[ -n "${REV02_OPENAPI:-}" || "${GAP002_MOCK:-0}" == 1 || "${GAP011_ADMISSION:-0}" == 1 ||
    "${DEV014_SETTINGS:-0}" == 1 ]]; then
    export QUESTION_MEDIA_ROOT="$sandbox/media" QUESTION_YOUTUBE_ENABLED=1
    mkdir -p "$QUESTION_MEDIA_ROOT/images"
    cp webroot/img/questions/dev007-diagram.png "$QUESTION_MEDIA_ROOT/images/prompt.png"
    cp webroot/img/questions/dev007-pair.png "$QUESTION_MEDIA_ROOT/images/explanation.png"
fi

if [[ "${DEV009_AUTH:-0}" == 1 || "${GAP011_ADMISSION:-0}" == 1 ]]; then
    # Put the latest witness on a separate mount outside the restored state.
    withdrawal_witness=$(mktemp -d /dev/shm/dev008-withdrawal-witness.XXXXXXXX)
    export WITHDRAWAL_TEST_STATE="$sandbox/withdrawal" WITHDRAWAL_TEST_WITNESS="$withdrawal_witness"
    export WITHDRAWAL_TEST_AUTH_EPOCH
    WITHDRAWAL_TEST_AUTH_EPOCH=$(php -r 'echo bin2hex(random_bytes(16));')
    mkdir "$WITHDRAWAL_TEST_STATE"
    printf '%s' '{"version":0,"records":[]}' >"$WITHDRAWAL_TEST_STATE/records"
    sha256sum "$WITHDRAWAL_TEST_STATE/records" | cut -d ' ' -f 1 | tr -d '\n' >"$withdrawal_witness/latest"
    touch "$withdrawal_witness/lock"
fi

port=${DEV008_HTTP_PORT:-8769}
origin="http://127.0.0.1:$port"
if [[ "${REV02_MEMBER:-0}" == 1 || "${DEV009_AUTH:-0}" == 1 || "${DEV012_REVIEW:-0}" == 1 ||
    "${DEV013_MYPAGE:-0}" == 1 || "${DEV014_SETTINGS:-0}" == 1 || "${GAP007_OPERATIONS:-0}" == 1 ||
    "${GAP002_MOCK:-0}" == 1 || "${GAP003_REVIEW:-0}" == 1 || "${GAP004_STATISTICS:-0}" == 1 ||
    "${GAP011_ADMISSION:-0}" == 1 || "${IMP_AD005_RESULTS:-0}" == 1 ]]; then
    export MEMBER_GOOGLE_CLIENT_ID=rev02-fixture.apps.googleusercontent.com
    export MEMBER_GOOGLE_CLIENT_SECRET=fixture-only
    export MEMBER_GOOGLE_CALLBACK_URL="$origin/account/login/callback"
    export MEMBER_POLICY_ROOT="$sandbox/policies"
    mkdir "$MEMBER_POLICY_ROOT"
    for policy in terms-fixture privacy-fixture terms-fixture-2; do
        digest=$(printf '%s' "$policy" | sha256sum | cut -d ' ' -f 1)
        printf '%s' "$policy" >"$MEMBER_POLICY_ROOT/$digest.txt"
    done
    if [[ "${DEV009_AUTH:-0}" == 1 ]]; then
        export DEV009_OIDC_FIXTURE_KEY="$sandbox/google.pem"
        openssl genpkey -quiet -algorithm RSA -out "$DEV009_OIDC_FIXTURE_KEY" -pkeyopt rsa_keygen_bits:2048
        php tests/Support/Dev008/member-fixtures.php policies
        server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/dev009-google.php")
    else
        if [[ "${REV02_MEMBER:-0}" == 1 ]]; then
            : "${REV02_OPENAPI:?Provide the official OpenAPI file for member verification}"
        fi
        php tests/Support/Dev008/member-fixtures.php >"$sandbox/members.json"
    fi
fi
if [[ "${GAP002_MOCK:-0}" == 1 || "${GAP003_REVIEW:-0}" == 1 ]]; then
    export GAP002_MOCK GAP003_REVIEW
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/history-fault.php")
fi
if [[ "${GAP011_ADMISSION:-0}" == 1 ]]; then
    export DEV009_OIDC_FIXTURE_KEY="$sandbox/admission-google.pem"
    openssl genpkey -quiet -algorithm RSA -out "$DEV009_OIDC_FIXTURE_KEY" -pkeyopt rsa_keygen_bits:2048
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/dev009-google.php")
    admission_witness=$(mktemp -d /dev/shm/dev008-admission.XXXXXXXX)
    export WITHDRAWAL_ADMISSION=isolated
    export WITHDRAWAL_ADMISSION_ROOT="$sandbox/admission"
    export WITHDRAWAL_ADMISSION_OBJECTS="$sandbox/ledger"
    export WITHDRAWAL_ADMISSION_WITNESS="$admission_witness"
    export WITHDRAWAL_RECEIPT_ENVIRONMENT=isolated-fixture
    export WITHDRAWAL_RECEIPT_BOUNDARY WITHDRAWAL_RECEIPT_KEY
    WITHDRAWAL_RECEIPT_BOUNDARY=$(php -r 'echo bin2hex(random_bytes(16));')
    WITHDRAWAL_RECEIPT_KEY=$(php -r 'echo bin2hex(random_bytes(32));')
    export WITHDRAWAL_ADMISSION_KEY
    WITHDRAWAL_ADMISSION_KEY=$(printf '61%.0s' {1..32})
    mkdir "$WITHDRAWAL_ADMISSION_ROOT" "$WITHDRAWAL_ADMISSION_OBJECTS"
    printf ready >"$WITHDRAWAL_ADMISSION_ROOT/publication"
    touch "$WITHDRAWAL_ADMISSION_ROOT/gate.lock" "$WITHDRAWAL_ADMISSION_ROOT/auth-flow.lock"
    printf '%s\n' '{"action":"init"}' | php tests/Support/Deletion/transition.php \
        "$WITHDRAWAL_ADMISSION_OBJECTS" "$WITHDRAWAL_ADMISSION_WITNESS" >/dev/null
fi
if [[ "${DEV014_SETTINGS:-0}" == 1 || "${DEV021_GUEST_RELEASE:-0}" == 1 ]]; then
    export QUALITY_APPROVED_RULES='{"publication-test":{"first":{"version":"ISOLATED-TEST","required_checks":["ANSWER","SCOPE"]},"second":{"version":"ISOLATED-TEST","required_checks":["ANSWER","SCOPE"]}}}'
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/admin-https.php")
fi
router=()
if [[ "${DEV021_GUEST_RELEASE:-0}" == 1 ]]; then
    unset MEMBER_LOGIN_SESSION_BASE
    php bin/cake.php admin_owner init release-owner >"$sandbox/release-admin"
    php tests/Support/Dev008/guest-release.php legacy-proof
    export QUESTION_MEDIA_ROOT="$sandbox/media" QUESTION_YOUTUBE_ENABLED=1
    mkdir -p "$QUESTION_MEDIA_ROOT/images"
    cp webroot/img/questions/dev007-diagram.png "$QUESTION_MEDIA_ROOT/images/prompt.png"
    cp webroot/img/questions/dev007-pair.png "$QUESTION_MEDIA_ROOT/images/explanation.png"
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/admin-https.php")
    export APP_RELEASE_MODE=guest APP_FULL_BASE_URL="$origin"
    export APP_RELEASE_FIXTURE_SHA
    APP_RELEASE_FIXTURE_SHA=$(git rev-parse HEAD)
    php tests/Support/Dev008/guest-release.php open
    router=(bin/isolated-http.php)
fi
if [[ "${IMP_AD004_DETAILS:-0}" == 1 ]]; then
    export QUESTION_MEDIA_ROOT="$sandbox/material-fixtures"
    export MATERIAL_CAMPAIGNS
    MATERIAL_CAMPAIGNS=$(PYTHONDONTWRITEBYTECODE=1 python3 tests/Support/Dev008/catalog_details.py --campaigns)
fi
if [[ "${IMP_AD005_RESULTS:-0}" == 1 ]]; then
    export QUESTION_MEDIA_ROOT="$sandbox/material-fixtures" GA4_MEASUREMENT_ID=G-FIXTURE20
    export MATERIAL_CAMPAIGNS
    MATERIAL_CAMPAIGNS=$(PYTHONDONTWRITEBYTECODE=1 python3 tests/Support/Dev008/result_materials.py --campaigns)
    server_options=(-d "auto_prepend_file=$PWD/tests/Support/Dev008/admin-https.php")
fi
PHP_CLI_SERVER_WORKERS=4 setsid php "${server_options[@]}" -S "127.0.0.1:$port" -t webroot "${router[@]}" > >(sed -u -E 's#(/account/login/callback)\?[^ ]*#\1?[redacted]#g' >"$sandbox/server.log") 2>&1 &
server=$!
for ((attempt = 0; attempt < 60; attempt++)); do
    kill -0 "$server"
    if curl -fsS "$origin/" >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
[[ "$attempt" -lt 60 ]]
if [[ "${AUT006_PUBLICATION:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/admin.py "$port" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox"
    exit
fi
if [[ "${IMP_AD004_DETAILS:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/catalog_details.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "${DEV008_SCREENSHOTS:-}"
    exit
fi
if [[ "${IMP_AD005_RESULTS:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/result_materials.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json" "${DEV008_SCREENSHOTS:-}"
    exit
fi
if [[ "${GAP011_DELETE:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/withdrawal_deletion.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json"
    exit
fi
if [[ "${GAP011_ADMISSION:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/withdrawal_admission.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json"
    exit
fi
if [[ "${GAP004_STATISTICS:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/statistics.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json" \
        "${DEV008_SCREENSHOTS:-tmp/gap004-screenshots}"
    exit
fi
if [[ "${GAP003_REVIEW:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/effective_review.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json"
    exit
fi
if [[ "${GAP002_MOCK:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/mock_test.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json"
    exit
fi
if [[ "${GAP007_OPERATIONS:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/operation_context.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json"
    exit
fi
if [[ "${DEV014_SETTINGS:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/admin.py "$port" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox"
    if [[ "${DEV018_PUBLICATION_ONLY:-0}" == 1 || "${DEV018_PUBLICATION_ONLY:-0}" == groups ]]; then
        exit
    fi
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/settings.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json" \
        "${DEV008_SCREENSHOTS:-tmp/dev014-screenshots}"
    exit
fi
if [[ "${DEV009_AUTH:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/account.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "${DEV008_SCREENSHOTS:-tmp/dev009-screenshots}"
fi
if [[ "${DEV013_MYPAGE:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/mypage.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json" \
        "${DEV008_SCREENSHOTS:-tmp/dev013-screenshots}"
    exit
fi
if [[ "${DEV012_REVIEW:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/review.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json" \
        "${DEV008_SCREENSHOTS:-tmp/dev012-screenshots}"
    exit
fi
if [[ "${REV02_MEMBER:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/member.py "$origin" "$REV02_OPENAPI" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox/members.json" \
        "${DEV008_SCREENSHOTS:-tmp/rev02-member-screenshots}"
    exit
fi
if [[ -n "${REV02_OPENAPI:-}" ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/rev02.py "$origin" "$REV02_OPENAPI" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "${DEV008_SCREENSHOTS:-tmp/rev02-screenshots}"
    exit
fi
if [[ "${DEV021_GUEST_RELEASE:-0}" == 1 ]]; then
    [[ $(curl -sS -o /dev/null -w '%{http_code}' -H 'Cookie: cw_member=forged; cw_member_login=stale' "$origin/mypage") == 200 ]]
    curl -fsS -H 'APP_RELEASE_MODE: member' -H 'Cookie: APP_RELEASE_MODE=member; cw_member=forged' \
        "$origin/mypage?APP_RELEASE_MODE=member" >"$sandbox/guest-mypage"
    if grep -q 'href="/account/' "$sandbox/guest-mypage"; then
        exit 1
    fi
    for endpoint in /account/login /account/login/callback /account/settings /account/withdrawal \
        /mypage/history /mypage/statistics/sample-ai/2026 /question-reports/new /certification-requests/new \
        /admin/members /admin/members/search /admin/question-reports /poc02/sessions /_dev/ui/standard /pages/home; do
        for method in GET HEAD POST PUT; do
            [[ $(curl -sS -o /dev/null -w '%{http_code}' -X "$method" "$origin$endpoint") == 404 ]]
        done
    done
    [[ $(curl -sS -o /dev/null -w '%{http_code}' -X POST -d 'reply=synthetic@example.invalid' "$origin/contact") == 404 ]]
    [[ $(curl -sS -o /dev/null -w '%{http_code}' -X POST -H 'X-Http-Method-Override: GET' \
        -d 'reply=synthetic@example.invalid' "$origin/contact") == 404 ]]
    for endpoint in /api/v1/history-migrations /api/v1/question-reports /api/v1/certification-requests /api/v1/unknown; do
        curl -sS -X POST "$origin$endpoint" | php -r '
        $error = json_decode(stream_get_contents(STDIN), true)["error"] ?? [];
        exit(($error["code"] ?? null) === "NOT_FOUND" && isset($error["request_id"]) ? 0 : 1);'
    done
    php bin/cake.php purge_guest_sessions
    if APP_RELEASE_MODE=member php bin/cake.php purge_guest_sessions \
        || APP_RELEASE_MODE=unexpected php bin/cake.php purge_guest_sessions \
        || php bin/cake.php purge_guest_sessions --release-mode=member; then
        exit 1
    fi
    for command in purge_history_migrations purge_login_sessions recover_withdrawals report_notifications isolated_backups \
        purge_operation_receipts migrations admin_owner help version; do
        if php bin/cake.php "$command" >/dev/null 2>&1; then
            echo "Unclassified command allowed: $command" >&2
            exit 1
        fi
    done
fi
python3 -u tests/Support/Dev008/browser.py "$origin" \
    "${DEV008_SCREENSHOTS:-tmp/dev008-screenshots}" --container "$container" \
    --executable "${DEV008_CHROMIUM:-/usr/bin/chromium}"

if [[ "${DEV021_GUEST_RELEASE:-0}" == 1 ]]; then
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/mock_test.py "$origin" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" ""
    PYTHONDONTWRITEBYTECODE=1 python3 -u tests/Support/Dev008/admin.py "$port" "$container" \
        "${DEV008_CHROMIUM:-/usr/bin/chromium}" "$sandbox"
    php tests/Support/Dev008/guest-release.php deny
    [[ $(curl -sS -o /dev/null -w '%{http_code}' "$origin/") == 503 ]]
    [[ $(curl -sS -o /dev/null -w '%{http_code}' "$origin/js/analytics.js") == 503 ]]
    [[ $(curl -sS -o /dev/null -w '%{http_code}' "$origin/admin/catalog/images/fixture-cover") == 503 ]]
    [[ $(curl -sS -o /dev/null -w '%{http_code}' -X POST "$origin/admin/catalog/1/1/images") == 503 ]]
    [[ $(curl -sS -o /dev/null -w '%{http_code}' "$origin/admin/catalog/drafts") == 503 ]]
    [[ $(curl -sS -o /dev/null -w '%{http_code}' -X POST "$origin/admin/catalog/imports") == 503 ]]
    if php bin/cake.php purge_guest_sessions; then
        exit 1
    fi
fi
