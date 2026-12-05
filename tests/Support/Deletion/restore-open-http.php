<?php
declare(strict_types=1);

use App\Poc\GoogleOidc;
use App\Service\Account\LoginSessionFiles;
use App\Service\Account\MemberSessions;

// Wait for the test listener without printing transient connection or fixture parsing errors.
// phpcs:disable Generic.PHP.NoSilencedErrors

/** Use the restored app's real router, Cookie checks and SSR learning form over loopback. */
function checkRestoredHttp(
    string $oldCookie,
    string $controlCookie,
    string $replacementCookie,
    string $oldGuest,
    string $oldBrowser,
    array $oldOperation,
    array $profile,
    array $oldWithdrawal,
    array $oldMigration,
): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    check(is_resource($socket), 'Allocate isolated HTTP port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    check(is_string($address), 'Read isolated HTTP address');
    $origin = 'http://' . $address;
    $env = getenv();
    $env['APP_FULL_BASE_URL'] = $origin;
    $env['DEBUG'] = 'false';
    $env['MEMBER_GOOGLE_CLIENT_ID'] = 'restore-fixture.apps.googleusercontent.com';
    $env['MEMBER_GOOGLE_CLIENT_SECRET'] = 'fixture-only';
    $env['MEMBER_GOOGLE_CALLBACK_URL'] = $origin . '/account/login/callback';
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $keyPath = dirname(LoginSessionFiles::directory()) . '/google-fixture.pem';
    check($key !== false && openssl_pkey_export_to_file($key, $keyPath), 'Prepare isolated Google fixture');
    $env['DEV009_OIDC_FIXTURE_KEY'] = $keyPath;
    $http = proc_open(
        ['php', '-d', 'auto_prepend_file=' . __DIR__ . '/../Dev008/dev009-google.php',
            '-S', $address, '-t', 'webroot', 'bin/isolated-http.php'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env,
    );
    check(is_resource($http), 'Start isolated application HTTP process');
    $fetch = static function (string $path, string $cookies = '', ?array $input = null) use ($origin): array {
        $headers = ['Cookie: ' . $cookies];
        if ($input !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $headers[] = 'Origin: ' . $origin;
        }
        $body = @file_get_contents($origin . $path, false, stream_context_create(['http' => [
            'method' => $input === null ? 'GET' : 'POST',
            'header' => $headers,
            'content' => $input === null ? '' : http_build_query($input),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 4,
        ]]));
        $lines = $http_response_header ?? [];
        $status = (int)substr($lines[0] ?? '', 9, 3);

        return [$status, (string)$body, $lines];
    };
    $header = static function (array $headers, string $name): ?string {
        foreach ($headers as $value) {
            if (stripos($value, $name . ': ') === 0) {
                return substr($value, strlen($name) + 2);
            }
        }

        return null;
    };
    $cookie = static function (array $headers, string $name): ?string {
        foreach ($headers as $line) {
            if (preg_match('/\ASet-Cookie: (' . preg_quote($name, '/') . '=[^;]*)/i', $line, $matches)) {
                return $matches[1];
            }
        }

        return null;
    };
    $formFields = static function (string $html, string $route): array {
        $form = new DOMDocument();
        check(@$form->loadHTML($html), 'Read restored form');
        $xpath = new DOMXPath($form);
        $inputs = $xpath->query('//form[@action="' . $route . '"]//input[@type="hidden"][@name]');
        check($inputs !== false, 'Locate restored form inputs');
        $result = [];
        foreach ($inputs as $field) {
            $name = $field->getAttribute('name');
            if (str_ends_with($name, '[]')) {
                $result[substr($name, 0, -2)][] = $field->getAttribute('value');
            } else {
                $result[$name] = $field->getAttribute('value');
            }
        }

        return $result;
    };
    try {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            [$status] = $fetch('/css/ui.css');
            if ($status !== 0) {
                break;
            }
            usleep(20000);
        } while (hrtime(true) < $deadline);
        check($status === 200, 'Static response passed the OPEN router');
        $root = (string)getenv('WITHDRAWAL_ADMISSION_ROOT');
        check(rename($root . '/publication', $root . '/publication-parked'), 'Simulate missing gate');
        try {
            check($fetch('/css/ui.css')[0] === 503, 'Missing publication blocks direct static assets');
            check($fetch('/account/settings', 'cw_member=' . $controlCookie)[0] === 503, 'Missing gate blocks HTTP');
        } finally {
            check(rename($root . '/publication-parked', $root . '/publication'), 'Put back isolated gate');
        }
        file_put_contents($root . '/publication', 'ready:managed-receipts');
        try {
            check($fetch('/css/ui.css')[0] === 503, 'Rolled-back local publication cannot serve static assets');
        } finally {
            file_put_contents($root . '/publication', 'CLOSED');
        }
        check($fetch('/account/settings', 'cw_member=' . $oldCookie)[0] === 401, 'Old member Cookie rejected via HTTP');
        $cookies = 'cw_member=' . $controlCookie;
        check($fetch('/account/settings', $cookies)[0] === 200, 'Control member can use the restored account route');
        check(
            $fetch('/account/settings', 'cw_member=' . $replacementCookie)[0] === 200,
            'Same numeric ID replacement can use the restored account route',
        );
        $preview = $fetch('/account/history-migration', $cookies . '; cw_guest=' . $oldGuest);
        check($preview[0] === 303 && $header($preview[2], 'Location') === '/', 'Old Guest migration is unavailable');
        [$status, $body, $headers] = $fetch('/account/withdrawal', $cookies);
        check($status === 200, 'Restored account can render the withdrawal form');
        $reauth = $formFields($body, '/account/withdrawal/reauth');
        check(isset($reauth['_csrfToken'], $reauth['account_context']), 'Current form has browser and CSRF bindings');
        $reply = $fetch('/account/withdrawal/confirm', $cookies . '; ' . $cookie($headers, 'csrfToken'), [
            '_csrfToken' => $reauth['_csrfToken'],
            'account_context' => $reauth['account_context'],
            'withdrawal_operation' => $oldWithdrawal[0],
            'withdrawal_context' => $oldWithdrawal[1],
            'confirmed' => '1',
        ]);
        check($reply[0] === 403, 'Old reauthentication proof is rejected by the restored confirmation route');
        $oldMigration['_csrfToken'] = $reauth['_csrfToken'];
        $oldMigration['consent'] = 'true';
        $migration = $fetch(
            '/account/history-migration',
            $cookies . '; cw_guest=' . $oldGuest . '; ' . $cookie($headers, 'csrfToken'),
            $oldMigration,
        );
        check($migration[0] === 403, 'Old signed migration context is rejected by the restored POST route');
        [$status, $body, $headers] = $fetch('/questions/practice-example-1', $cookies);
        check($status === 200, 'Restored published question responds');
        $input = $formFields($body, '/learning');
        $cookies .= '; ' . $cookie($headers, 'csrfToken');
        check(isset($input['operation_context'], $input['_csrfToken']), 'Fresh form includes signed operation and CSRF');
        unset($oldOperation['expires_at']);
        check(
            $fetch('/learning', $cookies, array_replace($input, $oldOperation))[0] === 403,
            'Previously signed operation is rejected by the restored HTTP route',
        );
        [$status] = $fetch('/learning', $cookies, $input);
        if ($status !== 303) {
            fwrite(STDERR, 'Restored learning POST status ' . $status . PHP_EOL);
        }
        check($status === 303, 'New learning operation commits via restored HTTP');

        // A filesystem rollback cannot revive the old, correctly formed OAuth browser bindings.
        $transaction = GoogleOidc::forMembers()->transaction(null) + [
            'purpose' => 'member-login', 'browserGeneration' => null, 'flow' => 0,
            'browser' => $oldBrowser, 'returnTo' => '/',
        ];
        $login = bin2hex(random_bytes(16));
        $sessionPath = LoginSessionFiles::directory() . '/sess_' . $login;
        file_put_contents($sessionPath, serialize(['transaction' => $transaction]));
        $loginCookie = LoginSessionFiles::COOKIE . '=' . $login;
        $callback = '/account/login/callback?' . http_build_query([
            'state' => $transaction['state'], 'error' => 'access_denied',
        ]);
        $result = $fetch($callback, $loginCookie);
        check($result[0] === 303 && $cookie($result[2], MemberSessions::COOKIE) === null, 'Old OAuth does not sign in');
        $notice = $fetch('/account/login', $cookie($result[2], LoginSessionFiles::COOKIE) ?? $loginCookie);
        check(str_contains($notice[1], 'ログインを続行できませんでした。'), 'Old OAuth is rejected before exchange');

        $login = bin2hex(random_bytes(16));
        $sessionPath = LoginSessionFiles::directory() . '/sess_' . $login;
        $confirmation = bin2hex(random_bytes(16));
        file_put_contents($sessionPath, serialize(['profile' => $profile + [
            'confirmation' => $confirmation, 'returnTo' => '/', 'expires' => time() + 300,
            'browser' => $oldBrowser, 'flow' => 0, 'generation' => null, 'browserGeneration' => null,
        ]]));
        [$status, $body, $headers] = $fetch('/account/login');
        check($status === 200, 'Fresh login form is available');
        $fresh = $formFields($body, '/account/login/start');
        $csrf = $cookie($headers, 'csrfToken');
        check(is_string($csrf) && isset($fresh['_csrfToken']), 'Fresh login has CSRF protection');
        $pending = $fetch('/account/login/consent', $csrf . '; ' . LoginSessionFiles::COOKIE . '=' . $login, [
            '_csrfToken' => $fresh['_csrfToken'], 'confirmation' => $confirmation, 'consent' => '1',
        ]);
        check($pending[0] === 409 && $cookie($pending[2], MemberSessions::COOKIE) === null, 'Old consent cannot sign in');
        $oauth = static function (array $profile) use ($fetch, $csrf, $fresh, $header, $cookie): array {
            $started = $fetch('/account/login/start', $csrf, $fresh);
            $redirect = $header($started[2], 'Location');
            $loginCookie = $cookie($started[2], LoginSessionFiles::COOKIE);
            check($started[0] === 303 && is_string($redirect) && is_string($loginCookie), 'Start fresh fixture OAuth');
            parse_str((string)parse_url($redirect, PHP_URL_QUERY), $params);
            $code = base64_encode(json_encode([
                'mode' => 'success', 'sub' => $profile['subject'], 'email' => $profile['email'],
                'nonce' => $params['nonce'], 'challenge' => $params['code_challenge'],
            ], JSON_THROW_ON_ERROR));
            $callback = '/account/login/callback?' . http_build_query(['state' => $params['state'], 'code' => $code]);

            return $fetch($callback, $loginCookie);
        };
        $freshLogin = $oauth($profile);
        $member = $cookie($freshLogin[2], MemberSessions::COOKIE);
        check($freshLogin[0] === 303 && is_string($member), 'Fresh fixture OAuth issues a new member Cookie');
        check($fetch('/account/settings', $member)[0] === 200, 'A fresh OAuth login can use the restored account');
        $registration = $oauth(['subject' => 'synthetic-new-restored-member', 'email' => 'new-restored@example.invalid']);
        $loginCookie = $cookie($registration[2], LoginSessionFiles::COOKIE);
        check($registration[0] === 303 && is_string($loginCookie), 'New member OAuth reaches consent');
        $cookies = $csrf . '; ' . $loginCookie;
        [$status, $body] = $fetch('/account/login', $cookies);
        check($status === 200, 'New member can review the policies');
        $consent = $formFields($body, '/account/login/consent');
        $registered = $fetch('/account/login/consent', $cookies, $consent + ['consent' => '1']);
        $member = $cookie($registered[2], MemberSessions::COOKIE);
        check(
            $registered[0] === 303 && is_string($member) && $fetch('/account/settings', $member)[0] === 200,
            'New member registration and consent succeed after OPEN',
        );
    } finally {
        proc_terminate($http);
        proc_close($http);
    }
}
