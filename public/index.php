<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Psr\Http\Message\RequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Slim\Factory\AppFactory;
use Slim\Factory\ServerRequestCreatorFactory;
use Slim\ResponseEmitter;
use claserre9\BrowserDownload;
use claserre9\FrontendAssets;
use claserre9\WebController;
use claserre9\WebTelegramClient;

require __DIR__ . '/../vendor/autoload.php';

if (PHP_SAPI === 'cli-server') {
    $url = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    // Let the built-in server send files of public/ itself, but only when public/ is its document
    // root: otherwise it would look for them elsewhere. FrontendAssets serves them in that case.
    $file = __DIR__ . $url;
    if (realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) === realpath(__DIR__) && is_file($file)) {
        return false;
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
\claserre9\TelegramSessionPath::restoreFromCookie(
    $_SESSION,
    $_COOKIE[\claserre9\TelegramSessionPath::COOKIE] ?? null
);

$dotenv = Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

$app = AppFactory::create();
$app->addRoutingMiddleware();
$app->addBodyParsingMiddleware();
$app->addErrorMiddleware(true, true, true);

$telegramClientConstructor = $GLOBALS['telegramWebClientConstructor'] ?? static function (int $apiId, string $apiHash, string $sessionPath): WebTelegramClient {
    return new WebTelegramClient($apiId, $apiHash, $sessionPath);
};
/** @var callable(int, string, string): WebTelegramClient $telegramClientConstructor */
$clientFactory = static function () use ($telegramClientConstructor): WebTelegramClient {
    $sessionsDir = __DIR__ . '/../sessions';
    static $client = null;

    if ($client === null) {
        if (!is_dir($sessionsDir)) {
            mkdir($sessionsDir, 0775, true);
        }
        if (!isset($_ENV['TELEGRAM_API_ID'], $_ENV['TELEGRAM_API_HASH'])) {
            throw new RuntimeException('TELEGRAM_API_ID and TELEGRAM_API_HASH must be set');
        }
        $client = $telegramClientConstructor(
            (int) $_ENV['TELEGRAM_API_ID'],
            (string) $_ENV['TELEGRAM_API_HASH'],
            \claserre9\TelegramSessionPath::forSession($_SESSION, $sessionsDir)
        );
    }

    return $client;
};

// Inside downloads/ rather than /tmp, which may be in memory and too small for large videos.
$controller = new WebController($clientFactory(...), __DIR__ . '/../downloads/.web-tmp');

// JSON API used by the React interface (frontend/).
$app->get('/api/login', [$controller, 'loginState']);
$app->post('/api/login/password', [$controller, 'loginPassword']);
$app->post('/api/logout', [$controller, 'logout']);
$app->get('/api/dialogs', [$controller, 'dialogs']);
$app->get('/api/media', [$controller, 'media']);
$app->get('/api/zip-progress', [$controller, 'zipProgress']);
$app->any('/api/{path:.*}', static function (Request $request, Response $response): Response {
    $response->getBody()->write('{"error":"Not found."}');
    return $response->withStatus(404)->withHeader('Content-Type', 'application/json; charset=UTF-8');
});

// Binary streams, opened directly by the browser (<img src>, download links).
$app->get('/thumbnail', [$controller, 'thumbnail']);
$app->get('/download', [$controller, 'download']);
$app->get('/preview', [$controller, 'preview']);
$app->get('/download-zip', [$controller, 'downloadZip']);

// The React interface: built assets under /build/, index.html for every page.
$app->get('/{path:.*}', new FrontendAssets(__DIR__ . '/build'));

$request = ServerRequestCreatorFactory::create()->createServerRequestFromGlobals();
$response = $app->handle($request);

// Keep the browser linked to its Telegram session for 30 days, independently of the
// short-lived PHP session; forget the link once the browser no longer has one (logout).
$telegramSessionId = \claserre9\TelegramSessionPath::idFrom($_SESSION);
if ($telegramSessionId !== null || isset($_COOKIE[\claserre9\TelegramSessionPath::COOKIE])) {
    $response = $response->withAddedHeader(
        'Set-Cookie',
        \claserre9\TelegramSessionPath::cookieHeader($telegramSessionId, $request->getUri()->getScheme() === 'https')
    );
}
if (!$response->hasHeader(BrowserDownload::STREAMED_RESPONSE_HEADER)) {
    (new ResponseEmitter())->emit($response);
}
