<?php

declare(strict_types=1);

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// Checks that PHP serves the React interface built by `npm --prefix frontend run build`.
$buildDirectory = __DIR__ . '/../public/build';
$expectedIndex = @file_get_contents($buildDirectory . '/index.html');
$assert($expectedIndex !== false, 'Build the interface first: npm --prefix frontend ci && npm --prefix frontend run build');
$assert(preg_match('#src="(/build/assets/[^"]+\.js)"#', $expectedIndex, $scriptMatch) === 1, 'The built page should load its script from /build/assets/.');
$assert(preg_match('#href="(/build/assets/[^"]+\.css)"#', $expectedIndex, $styleMatch) === 1, 'The built page should load its stylesheet from /build/assets/.');
$assets = [
    // The built-in server says application/javascript, FrontendAssets text/javascript: both are valid.
    $scriptMatch[1] => ['#^(text|application)/javascript#', (string) file_get_contents(__DIR__ . '/../public' . $scriptMatch[1])],
    $styleMatch[1] => ['#^text/css#', (string) file_get_contents(__DIR__ . '/../public' . $styleMatch[1])],
];

$request = static function (int $port, string $path, string $method = 'GET'): array {
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    $responseHeaders = $http_response_header;
    $status = 0;
    $headers = [];

    if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', $responseHeaders[0], $matches)) {
        $status = (int) $matches[1];
    }

    foreach (array_slice($responseHeaders, 1) as $header) {
        if (str_contains($header, ':')) {
            [$name, $value] = explode(':', $header, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    return [$status, $headers, $body === false ? '' : $body];
};

$projectRoot = dirname(__DIR__);
$publicRoot = $projectRoot . '/public';

foreach ([$projectRoot, $publicRoot] as $documentRoot) {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if (!is_resource($socket)) {
        throw new RuntimeException('An available local port should be reserved.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) strrchr((string) $address, ':'), 1);

    // The simulated Telegram client keeps the login page from contacting Telegram or creating real sessions.
    $serverEnvironment = getenv();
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
            $documentRoot,
            $projectRoot . '/tests/support/telegram_login_router.php',
        ],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
        $serverPipes,
        null,
        $serverEnvironment
    );
    if (!is_resource($server)) {
        throw new RuntimeException('The HTTP test server should start.');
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
        $assert($serverReady, 'The HTTP test server should accept requests.');

        // Every page of the app is the React entry point; the browser-side router shows the right one.
        foreach (['/', '/login', '/media?chat=%40channel&type=photo'] as $page) {
            [$pageStatus, $pageHeaders, $pageBody] = $request($port, $page);
            $assert($pageStatus === 200, $page . ' should load with document root ' . $documentRoot . '.');
            $assert(str_starts_with($pageHeaders['content-type'] ?? '', 'text/html'), $page . ' should be HTML.');
            $assert($pageBody === $expectedIndex, $page . ' should be the built index.html.');
        }

        foreach ($assets as $path => [$type, $contents]) {
            [$assetStatus, $assetHeaders, $assetBody] = $request($port, $path);
            $assert($assetStatus === 200, $path . ' should load with document root ' . $documentRoot . '.');
            $assert(preg_match($type, $assetHeaders['content-type'] ?? '') === 1, $path . ' should be served as ' . $type . ', not ' . ($assetHeaders['content-type'] ?? 'nothing') . ' (document root ' . $documentRoot . ').');
            $assert($assetBody === $contents, $path . ' should contain the built file.');

            [$headStatus, $headHeaders, $headBody] = $request($port, $path, 'HEAD');
            $assert($headStatus === 200 && preg_match($type, $headHeaders['content-type'] ?? '') === 1, 'HEAD should succeed for ' . $path . '.');
            $assert($headBody === '', 'HEAD should not return a response body.');
        }

        foreach (['/missing-resource.css', '/style.css', '/build/assets/missing.js', '/build/assets/..%2F..%2F..%2Fcomposer.json'] as $missing) {
            [$missingStatus] = $request($port, $missing);
            $assert($missingStatus === 404, $missing . ' should not be served (document root ' . $documentRoot . ').');
        }

        [$unknownApiStatus, $unknownApiHeaders] = $request($port, '/api/missing');
        $assert($unknownApiStatus === 404 && str_starts_with($unknownApiHeaders['content-type'] ?? '', 'application/json'), 'An unknown API path should be a JSON 404, not the React page.');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}

fwrite(STDOUT, "Frontend asset HTTP tests passed.\n");