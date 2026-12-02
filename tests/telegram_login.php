<?php

declare(strict_types=1);

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

/**
 * POST bodies are sent as JSON, like the React interface does, unless $asForm is true
 * (what a cross-site HTML form could send).
 */
$request = static function (int $port, string $path, string $method = 'GET', array $form = [], ?string $cookie = null, bool $asForm = false): array {
    $headers = [];
    if ($cookie !== null) {
        $headers[] = 'Cookie: ' . $cookie;
    }
    $content = '';
    if ($method === 'POST') {
        $content = $asForm ? http_build_query($form) : json_encode((object) $form, JSON_THROW_ON_ERROR);
        $headers[] = 'Content-Type: ' . ($asForm ? 'application/x-www-form-urlencoded' : 'application/json');
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    $parsedHeaders = [];

    if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', $responseHeaders[0], $matches)) {
        $status = (int) $matches[1];
    }
    foreach (array_slice($responseHeaders, 1) as $header) {
        if (str_contains($header, ':')) {
            [$name, $value] = explode(':', $header, 2);
            $name = strtolower(trim($name));
            $parsedHeaders[$name] = isset($parsedHeaders[$name]) && $name === 'set-cookie'
                ? $parsedHeaders[$name] . "\n" . trim($value)
                : trim($value);
        }
    }

    $body = $body === false ? '' : $body;
    $json = json_decode($body, true);

    return [$status, $parsedHeaders, $body, is_array($json) ? $json : []];
};

$cookieFrom = static function (array $headers): ?string {
    $setCookie = $headers['set-cookie'] ?? '';
    if (preg_match('/\b' . preg_quote(session_name(), '/') . '=([^;]+)/', $setCookie, $matches) !== 1) {
        return null;
    }

    return session_name() . '=' . $matches[1];
};

$telegramCookieFrom = static function (array $headers): ?string {
    if (preg_match('/^tg_session=([^;]*);[^\n]*/m', $headers['set-cookie'] ?? '', $matches) !== 1) {
        return null;
    }

    return $matches[0];
};

$sessionIdFrom = static function (string $cookie): string {
    $prefix = session_name() . '=';
    return str_starts_with($cookie, $prefix) ? substr($cookie, strlen($prefix)) : '';
};

$readSession = static function (string $sessionId): array {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('A test PHP session should start.');
    }
    $session = $_SESSION;
    session_abort();

    return $session;
};

$updateSession = static function (string $sessionId, array $values): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('A test PHP session should start for updates.');
    }
    $_SESSION = array_merge($_SESSION, $values);
    session_write_close();
};

$sessionSavePath = session_save_path();
$sessionPathParts = explode(';', is_string($sessionSavePath) ? $sessionSavePath : '');
$sessionDirectory = end($sessionPathParts);
if (!is_string($sessionDirectory) || $sessionDirectory === '') {
    throw new RuntimeException('The PHP session directory should be available for the HTTP test.');
}

$projectRoot = dirname(__DIR__);
$legacySessionId = 'legacy' . bin2hex(random_bytes(16));
$waitingSessionId = 'waiting' . bin2hex(random_bytes(16));
$sessionIds = [$legacySessionId, $waitingSessionId];
session_id($legacySessionId);
if (!session_start()) {
    throw new RuntimeException('The legacy test PHP session should start.');
}
$_SESSION = ['logged_in' => true];
session_write_close();
session_id($waitingSessionId);
if (!session_start()) {
    throw new RuntimeException('The waiting-code test PHP session should start.');
}
$waitingTelegramId = bin2hex(random_bytes(32));
$_SESSION = [
    // A phone-code login left pending by an older version of the app.
    'step' => 'code',
    'phone' => '+12025550125',
    'login_phone_code_hash' => 'old-secret-hash',
    'telegram_session_id' => $waitingTelegramId,
];
session_write_close();

$socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!is_resource($socket)) {
    throw new RuntimeException('An available local port should be reserved.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr((string) strrchr((string) $address, ':'), 1);

$serverEnvironment = getenv();
if (!is_array($serverEnvironment)) {
    $serverEnvironment = [];
}
$serverEnvironment['TELEGRAM_API_ID'] = '12345';
$serverEnvironment['TELEGRAM_API_HASH'] = 'simulated-api-hash';
$server = proc_open(
    [
        PHP_BINARY,
        '-d',
        'variables_order=EGPCS',
        '-S',
        '127.0.0.1:' . $port,
        '-t',
        $projectRoot . '/public',
        $projectRoot . '/tests/support/telegram_login_router.php',
    ],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
    $serverPipes,
    null,
    $serverEnvironment
);
if (!is_resource($server)) {
    throw new RuntimeException('The Telegram login test server should start.');
}

try {
    $serverReady = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $connection = @fsockopen('127.0.0.1', $port, $connectionErrorCode, $connectionErrorMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $serverReady = true;
            break;
        }
        usleep(50000);
    }
    $assert($serverReady, 'The Telegram login test server should accept requests.');

    [$legacyStatus] = $request($port, '/api/dialogs', 'GET', [], session_name() . '=' . $legacySessionId);
    $assert($legacyStatus === 200, 'A PHP session already authenticated before the change should keep working.');
    $legacySnapshot = $readSession($legacySessionId);
    $assert(
        ($legacySnapshot['simulated_telegram_session_path'] ?? null) === $projectRoot . '/public/../sessions/web.session',
        'An existing authenticated PHP session should continue using sessions/web.session.'
    );

    [$waitingStatus, , $waitingBody, $waiting] = $request($port, '/api/login', 'GET', [], session_name() . '=' . $waitingSessionId);
    $assert($waitingStatus === 200 && ($waiting['status'] ?? null) === 'qr' && str_starts_with($waiting['qrImage'] ?? '', 'data:image/svg+xml;base64,'), 'An old pending phone-code step should now get a QR code.');
    $assert(!str_contains($waitingBody, 'old-secret-hash') && !str_contains($waitingBody, '+12025550125'), 'An old code hash or phone number must not be exposed.');
    $updateSession($waitingSessionId, ['simulated_qr_scan' => 'logged_in']);
    [, , , $waitingLogin] = $request($port, '/api/login', 'GET', [], session_name() . '=' . $waitingSessionId);
    $waitingSnapshot = $readSession($waitingSessionId);
    $assert(($waitingLogin['status'] ?? null) === 'logged_in' && ($waitingSnapshot['logged_in'] ?? false) === true, 'An old pending login should complete by QR code.');
    $assert(!isset($waitingSnapshot['login_phone_code_hash']) && !isset($waitingSnapshot['phone']) && !isset($waitingSnapshot['step']), 'Logging in should drop old phone-code data.');

    // Browser A: the login state has a QR code right away.
    [$loginStatus, $loginHeaders, $loginBody, $login] = $request($port, '/api/login');
    $assert($loginStatus === 200 && ($login['status'] ?? null) === 'qr', 'A new browser should be asked to scan a QR code.');
    $assert(str_starts_with($login['qrImage'] ?? '', 'data:image/svg+xml;base64,'), 'The QR code should be sent as an image data URL, not as markup.');
    $assert(($login['expiresIn'] ?? null) === 30, 'The login state should say when the code expires.');
    $assert(!str_contains($loginBody, '<svg'), 'The QR SVG should be embedded as an image, not as inline markup.');
    $assert(str_starts_with($loginHeaders['content-type'] ?? '', 'application/json'), 'The login state should be JSON.');
    $browserACookie = $cookieFrom($loginHeaders);
    $assert($browserACookie !== null, 'The first browser should receive a PHP session cookie.');
    $browserASessionId = $sessionIdFrom($browserACookie);
    $sessionIds[] = $browserASessionId;
    $browserASession = $readSession($browserASessionId);
    $browserAPath = $browserASession['simulated_telegram_session_path'] ?? null;
    $assert(is_string($browserAPath) && str_ends_with($browserAPath, '/web-' . ($browserASession['telegram_session_id'] ?? '') . '.session'), 'QR login should use the browser-specific Telegram session.');

    [$earlyPasswordStatus, , , $earlyPassword] = $request($port, '/api/login/password', 'POST', ['password' => 'valid-password'], $browserACookie);
    $assert($earlyPasswordStatus === 409 && ($earlyPassword['status'] ?? null) === 'qr', 'A password must not be accepted before the QR code is scanned.');
    $assert(($readSession($browserASessionId)['logged_in'] ?? false) !== true, 'A password sent before the scan must not log in.');

    $updateSession($browserASessionId, ['simulated_qr_failure' => true]);
    [$qrErrorStatus, , , $qrError] = $request($port, '/api/login', 'GET', [], $browserACookie);
    $assert($qrErrorStatus === 200 && ($qrError['status'] ?? null) === 'qr' && ($qrError['error'] ?? null) === 'QR login error: Telegram refused the simulated QR login.', 'QR login errors should be reported, and the page keeps polling.');
    $updateSession($browserASessionId, ['simulated_qr_failure' => false]);

    $updateSession($browserASessionId, ['simulated_qr_scan' => 'logged_in']);
    [$qrDoneStatus, , , $qrDone] = $request($port, '/api/login', 'GET', [], $browserACookie);
    $assert($qrDoneStatus === 200 && ($qrDone['status'] ?? null) === 'logged_in', 'A scanned QR code should complete login.');
    [$browserAHomeStatus, $browserAHomeHeaders] = $request($port, '/api/dialogs', 'GET', [], $browserACookie);
    $assert($browserAHomeStatus === 200, 'A QR-authenticated browser should reach the conversation directory.');
    [, , , $loggedInLogin] = $request($port, '/api/login', 'GET', [], $browserACookie);
    $assert(($loggedInLogin['status'] ?? null) === 'logged_in', 'A logged-in browser should be reported as logged in without a new QR code.');

    // The browser keeps a 30-day link to its Telegram session, independent of the PHP session.
    $browserATelegramId = $readSession($browserASessionId)['telegram_session_id'] ?? '';
    $linkCookie = $telegramCookieFrom($browserAHomeHeaders);
    $assert($linkCookie !== null && str_starts_with($linkCookie, 'tg_session=' . $browserATelegramId . ';'), 'A logged-in browser should receive the Telegram session cookie.');
    $assert(str_contains($linkCookie, 'Max-Age=2592000') && str_contains($linkCookie, 'HttpOnly') && str_contains($linkCookie, 'SameSite=Lax'), 'The Telegram session cookie should last 30 days and be HttpOnly.');

    // Simulate an expired PHP session (browser restart or server-side cleanup): only the link cookie remains.
    $linkOnly = 'tg_session=' . $browserATelegramId;
    [$restoredStatus, $restoredHeaders] = $request($port, '/api/dialogs', 'GET', [], $linkOnly);
    $assert($restoredStatus === 200, 'An authorized Telegram session should be restored without logging in again.');
    $restoredCookie = $cookieFrom($restoredHeaders);
    $assert($restoredCookie !== null, 'The restored browser should receive a new PHP session.');
    $sessionIds[] = $sessionIdFrom($restoredCookie);
    $restoredSession = $readSession($sessionIdFrom($restoredCookie));
    $assert(($restoredSession['logged_in'] ?? false) === true && ($restoredSession['telegram_session_id'] ?? null) === $browserATelegramId, 'The restored PHP session should use the same Telegram session.');
    $assert(($restoredSession['simulated_telegram_session_path'] ?? null) === $browserAPath, 'The restored browser should reuse the same Telegram session files.');
    [, $restoredLoginHeaders, , $restoredLogin] = $request($port, '/api/login', 'GET', [], $linkOnly);
    $assert(($restoredLogin['status'] ?? null) === 'logged_in', 'A restored browser should be reported as logged in.');
    $restoredLoginCookie = $cookieFrom($restoredLoginHeaders);
    if ($restoredLoginCookie !== null) {
        $sessionIds[] = $sessionIdFrom($restoredLoginCookie);
    }

    // A restored session that cannot be checked right now is retried, never replaced by a new QR code.
    $unreachable = sys_get_temp_dir() . '/simulated-telegram-unreachable-' . md5($browserAPath);
    file_put_contents($unreachable, '1');
    try {
        [$downStatus, $downHeaders] = $request($port, '/api/dialogs', 'GET', [], $linkOnly);
        $assert($downStatus === 401, 'An unverifiable restored session should not reach the directory yet.');
        $downCookie = $cookieFrom($downHeaders);
        $assert($downCookie !== null, 'The unverifiable restored browser should receive a PHP session.');
        $sessionIds[] = $sessionIdFrom($downCookie);
        [$waitStatus, , , $wait] = $request($port, '/api/login', 'GET', [], $downCookie . '; ' . $linkOnly);
        $assert($waitStatus === 200 && ($wait['status'] ?? null) === 'reconnecting', 'The login state should say it is reconnecting.');
        $assert(!isset($wait['qrImage']), 'No QR code should be sent while the restored session is being checked.');
        $downSession = $readSession($sessionIdFrom($downCookie));
        $assert(($downSession['telegram_session_restored'] ?? false) === true && !isset($downSession['simulated_qr_polls']), 'The restore should stay pending and no QR login should start.');
    } finally {
        @unlink($unreachable);
    }
    [, , , $back] = $request($port, '/api/login', 'GET', [], $downCookie . '; ' . $linkOnly);
    $assert(($back['status'] ?? null) === 'logged_in', 'Once reachable again, the restored session should log in without a new QR code.');
    $assert(($readSession($sessionIdFrom($downCookie))['logged_in'] ?? false) === true, 'The retried restore should complete the login.');

    foreach (['tg_session=../web.session', 'tg_session=' . str_repeat('a', 64)] as $badLink) {
        [$badStatus, $badHeaders] = $request($port, '/api/dialogs', 'GET', [], $badLink);
        $assert($badStatus === 401, 'Invalid or unauthorized session cookies must not grant access.');
        $badCookie = $cookieFrom($badHeaders);
        if ($badCookie !== null) {
            $sessionIds[] = $sessionIdFrom($badCookie);
        }
    }

    // Browser B: independent session, account with two-step verification.
    [, $browserBHeaders] = $request($port, '/api/login');
    $browserBCookie = $cookieFrom($browserBHeaders);
    $assert($browserBCookie !== null, 'The second browser should receive its own PHP session cookie.');
    $browserBSessionId = $sessionIdFrom($browserBCookie);
    $sessionIds[] = $browserBSessionId;
    $browserBPath = $readSession($browserBSessionId)['simulated_telegram_session_path'] ?? null;
    $assert(is_string($browserBPath) && $browserBPath !== $browserAPath, 'Two browsers should use different Telegram session files.');
    $updateSession($browserBSessionId, ['simulated_qr_scan' => 'password']);
    [, , , $passwordStep] = $request($port, '/api/login', 'GET', [], $browserBCookie);
    $assert(($passwordStep['status'] ?? null) === 'password' && ($readSession($browserBSessionId)['step'] ?? null) === 'password', 'A QR login on a 2FA account should move to the password step.');
    $pollsBefore = $readSession($browserBSessionId)['simulated_qr_polls'] ?? 0;
    [, , , $stillPassword] = $request($port, '/api/login', 'GET', [], $browserBCookie);
    $assert(($stillPassword['status'] ?? null) === 'password' && ($readSession($browserBSessionId)['simulated_qr_polls'] ?? 0) === $pollsBefore, 'The password step should stay without starting a new QR login.');
    [$formPasswordStatus] = $request($port, '/api/login/password', 'POST', ['password' => 'valid-password'], $browserBCookie, true);
    $assert($formPasswordStatus === 415 && ($readSession($browserBSessionId)['logged_in'] ?? false) !== true, 'A form-encoded (cross-site) password post must be refused.');
    [$wrongPasswordStatus, , , $wrongPassword] = $request($port, '/api/login/password', 'POST', ['password' => 'wrong'], $browserBCookie);
    $assert($wrongPasswordStatus === 422 && ($wrongPassword['error'] ?? null) === 'Login error: Invalid simulated Telegram password.', 'A rejected 2FA password should be reported.');
    $assert(($wrongPassword['status'] ?? null) === 'password', 'A rejected 2FA password should keep the password step.');
    [$validPasswordStatus, , , $validPassword] = $request($port, '/api/login/password', 'POST', ['password' => 'valid-password'], $browserBCookie);
    $assert($validPasswordStatus === 200 && ($validPassword['status'] ?? null) === 'logged_in' && ($readSession($browserBSessionId)['logged_in'] ?? false) === true, 'The 2FA password should complete the QR login.');
    [$browserBHomeStatus] = $request($port, '/api/dialogs', 'GET', [], $browserBCookie);
    $assert($browserBHomeStatus === 200, 'The second browser should authenticate independently.');

    // Logout ends the Telegram session itself and forgets the link cookie; only the React page (JSON) can trigger it.
    [$formLogoutStatus] = $request($port, '/api/logout', 'POST', [], $browserACookie, true);
    [$getLogoutStatus] = $request($port, '/api/logout', 'GET', [], $browserACookie);
    $assert($formLogoutStatus === 415 && $getLogoutStatus === 404, 'Logout must not be triggered by a cross-site form or link.');
    $assert(!is_file(sys_get_temp_dir() . '/simulated-telegram-logout-' . md5($browserAPath)), 'A refused logout must keep the Telegram session.');
    [$logoutStatus, $logoutHeaders, , $logout] = $request($port, '/api/logout', 'POST', [], $browserACookie . '; ' . $linkOnly);
    $assert($logoutStatus === 200 && ($logout['status'] ?? null) === 'logged_out', 'Logout should succeed.');
    $assert(is_file(sys_get_temp_dir() . '/simulated-telegram-logout-' . md5($browserAPath)), 'Logout should log the Telegram session out, not only the PHP session.');
    $clearedCookie = $telegramCookieFrom($logoutHeaders);
    $assert($clearedCookie !== null && str_starts_with($clearedCookie, 'tg_session=;') && str_contains($clearedCookie, 'Max-Age=0'), 'Logout should delete the Telegram session cookie.');
    [$loggedOutStatus] = $request($port, '/api/dialogs', 'GET', [], $browserACookie);
    $assert($loggedOutStatus === 401, 'A logged-out browser should no longer reach the directory.');
    [$afterLogoutStatus, $afterLogoutHeaders] = $request($port, '/api/dialogs', 'GET', [], $linkOnly);
    $assert($afterLogoutStatus === 401, 'A logged-out Telegram session must not be restored from an old cookie.');
    $afterLogoutCookie = $cookieFrom($afterLogoutHeaders);
    if ($afterLogoutCookie !== null) {
        $sessionIds[] = $sessionIdFrom($afterLogoutCookie);
    }
    [$otherBrowserStatus] = $request($port, '/api/dialogs', 'GET', [], $browserBCookie);
    $assert($otherBrowserStatus === 200, 'Logging out of one browser should not log out another.');
} finally {
    proc_terminate($server);
    foreach (glob(sys_get_temp_dir() . '/simulated-telegram-{auth,logout}-*', GLOB_BRACE) ?: [] as $marker) {
        unlink($marker);
    }
    proc_close($server);
    foreach (array_unique(array_filter($sessionIds, static fn(string $id): bool => $id !== '')) as $sessionId) {
        $sessionFile = rtrim($sessionDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
        if (is_file($sessionFile)) {
            unlink($sessionFile);
        }
    }
}

fwrite(STDOUT, "Telegram login HTTP tests passed.\n");