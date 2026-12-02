<?php

declare(strict_types=1);

namespace claserre9;

use Closure;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class WebController
{
    private const DIALOG_CACHE_VERSION = 3;

    /**
     * @param Closure(): WebTelegramClient $clientFactory
     * @param string $temporaryDirectory Where each media of a ZIP download waits until it is added to the archive.
     */
    public function __construct(
        private readonly Closure $clientFactory,
        private readonly string $temporaryDirectory,
    ) {
    }

    /** Conversation directory: GET /api/dialogs?q=&page=&refresh=1 */
    public function dialogs(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $this->unauthorized($response);
        }

        $params = $request->getQueryParams();
        $query = is_string($params['q'] ?? null) ? trim($params['q']) : '';
        $page = filter_var($params['page'] ?? 1, FILTER_VALIDATE_INT);
        $page = $page === false ? 1 : $page;
        $refresh = ($params['refresh'] ?? '') === '1';
        $error = '';

        if (
            $refresh
            || ($_SESSION['dialogs_version'] ?? null) !== self::DIALOG_CACHE_VERSION
            || !isset($_SESSION['dialogs'])
            || !is_array($_SESSION['dialogs'])
        ) {
            try {
                $_SESSION['dialogs'] = ($this->clientFactory)()->getConversations();
                $_SESSION['dialogs_version'] = self::DIALOG_CACHE_VERSION;
            } catch (\Throwable $e) {
                $error = 'Error loading conversations: ' . $e->getMessage();
            }
        }

        $dialogs = is_array($_SESSION['dialogs'] ?? null) ? $_SESSION['dialogs'] : [];
        $directory = DialogDirectory::filterAndPaginate($dialogs, $query, $page);
        $items = [];
        foreach ($directory['items'] as $dialog) {
            $items[] = [
                // Numeric IDs are sent as strings: channel IDs do not all fit in a JavaScript number.
                'id' => (string) $dialog['id'],
                'name' => (string) $dialog['name'],
                'type' => (string) $dialog['type'],
                'username' => (string) ($dialog['username'] ?? ''),
            ];
        }

        return $this->json($response, [
            'query' => $query,
            'error' => $error,
            'items' => $items,
            'total' => $directory['total'],
            'page' => $directory['page'],
            'pages' => $directory['pages'],
        ]);
    }

    /**
     * Login state, polled by the login page: GET /api/login.
     * Status is logged_in, qr (scan the code), password (two-step verification) or reconnecting.
     */
    public function loginState(Request $request, Response $response): Response
    {
        if ($this->isLoggedIn()) {
            return $this->json($response, ['status' => 'logged_in']);
        }

        // QR code is the only login method; the password step follows a scan on accounts with 2FA.
        // A browser whose Telegram session could not be checked yet is never shown a QR code:
        // the page retries the check instead, so a temporary failure does not ask for a new login.
        if (($_SESSION['telegram_session_restored'] ?? false) === true) {
            return $this->json($response, ['status' => 'reconnecting']);
        }
        if (($_SESSION['step'] ?? null) === 'password') {
            return $this->json($response, ['status' => 'password']);
        }

        try {
            $qr = ($this->clientFactory)()->qrLogin();
        } catch (\Throwable $e) {
            return $this->json($response, ['status' => 'qr', 'error' => 'QR login error: ' . $e->getMessage()]);
        }
        if ($qr['status'] === 'logged_in') {
            $this->completeLogin();
            return $this->json($response, ['status' => 'logged_in']);
        }
        if ($qr['status'] === 'password') {
            $_SESSION['step'] = 'password';
            return $this->json($response, ['status' => 'password']);
        }

        return $this->json($response, [
            'status' => 'qr',
            'qrImage' => 'data:image/svg+xml;base64,' . base64_encode($qr['svg']),
            'expiresIn' => $qr['expires_in'],
        ]);
    }

    /** Two-step verification after a QR scan: POST /api/login/password {"password": "..."} */
    public function loginPassword(Request $request, Response $response): Response
    {
        $data = $this->jsonBody($request);
        if ($data === null) {
            return $this->json($response, ['error' => 'Expected a JSON request.'], 415);
        }
        if ($this->isLoggedIn()) {
            return $this->json($response, ['status' => 'logged_in']);
        }
        if (($_SESSION['step'] ?? null) !== 'password') {
            return $this->json($response, ['status' => 'qr', 'error' => 'No password is expected: scan the QR code first.'], 409);
        }

        try {
            if (!is_string($data['password'] ?? null)) {
                throw new \InvalidArgumentException('Password must be text.');
            }
            ($this->clientFactory)()->completePassword($data['password']);
        } catch (\Throwable $e) {
            return $this->json($response, ['status' => 'password', 'error' => 'Login error: ' . $e->getMessage()], 422);
        }
        $this->completeLogin();

        return $this->json($response, ['status' => 'logged_in']);
    }

    /** POST /api/logout */
    public function logout(Request $request, Response $response): Response
    {
        if ($this->jsonBody($request) === null) {
            return $this->json($response, ['error' => 'Expected a JSON request.'], 415);
        }

        $hasTelegramSession = TelegramSessionPath::idFrom($_SESSION) !== null
            || ($_SESSION['logged_in'] ?? false) === true;
        if ($hasTelegramSession) {
            try {
                ($this->clientFactory)()->logout();
            } catch (\Throwable $e) {
                // The local session files are already gone; the Telegram-side authorization may
                // survive and can be ended from Settings → Devices in the official app.
                error_log('Telegram logout failed: ' . $e->getMessage());
            }
        }

        $_SESSION = [];
        session_destroy();

        return $this->json($response, ['status' => 'logged_out']);
    }

    /** Photos and files of a chat, newest first: GET /api/media?chat=&type=&offset= */
    public function media(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $this->unauthorized($response);
        }

        $params = $request->getQueryParams();
        $chat = is_string($params['chat'] ?? null) ? trim($params['chat']) : '';
        $type = is_string($params['type'] ?? null) && in_array($params['type'], MediaType::FILTERS, true) ? $params['type'] : '';
        $offsetId = isset($params['offset']) ? (int) $params['offset'] : 0;
        if ($chat === '') {
            return $this->json($response, ['error' => 'No chat selected.'], 400);
        }

        $messages = [];
        $nextOffset = 0;
        $error = '';
        try {
            $client = ($this->clientFactory)();
            // Only photos and documents are listed: text, link previews and polls have nothing to download.
            $page = MediaPage::collect(
                static fn (int $offset, int $limit): array => $client->getMedia($chat, $type, $offset, $limit),
                $type,
                max(0, $offsetId),
            );
            $messages = $page['messages'];
            $nextOffset = $page['nextOffset'];
        } catch (\Throwable $e) {
            $error = 'Error fetching media: ' . $e->getMessage();
        }

        $items = [];
        if ($messages !== []) {
            $client = ($this->clientFactory)();
            foreach ($messages as $message) {
                $items[] = $this->mediaItem($client, $chat, $message);
            }
        }

        return $this->json($response, [
            'chat' => $chat,
            'type' => $type,
            'error' => $error,
            'items' => $items,
            'nextOffset' => $nextOffset > 0 ? $nextOffset : null,
        ]);
    }

    public function thumbnail(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $response->withStatus(401);
        }
        // A page loads many thumbnails at once: release the session so they are not serialized.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $params = $request->getQueryParams();
        $chat = $params['chat'] ?? null;
        $id = isset($params['id']) ? (int) $params['id'] : 0;
        if (!is_string($chat) || trim($chat) === '' || $id <= 0) {
            return $response->withStatus(400);
        }

        try {
            $image = ($this->clientFactory)()->thumbnail($chat, $id);
        } catch (\Throwable $e) {
            error_log("Thumbnail of message $id in $chat failed: " . $e->getMessage());
            return $response->withStatus(404);
        }
        if ($image === null) {
            return $response->withStatus(404);
        }

        // Thumbnails are JPEG, or WebP for images sent as files.
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($image);
        $type = in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $type : 'image/jpeg';
        $response->getBody()->write($image);

        return $response
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Length', (string) strlen($image))
            ->withHeader('Cache-Control', 'private, max-age=604800')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function download(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $this->redirect($response, '/login');
        }

        $params = $request->getQueryParams();
        $chat = $params['chat'] ?? null;
        $id = isset($params['id']) ? (int) $params['id'] : 0;

        if (!is_string($chat) || $chat === '' || $id === 0) {
            $response->getBody()->write('Invalid request');
            return $response->withStatus(400);
        }

        return BrowserDownload::stream($response, function () use ($chat, $id): void {
            ($this->clientFactory)()->downloadToBrowser($chat, $id);
        });
    }

    /**
     * A photo or video shown in the page before it is downloaded: GET /preview?chat=&id=
     * Loaded by <img> and <video> elements, which send range requests to seek in videos.
     */
    public function preview(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $response->withStatus(401);
        }

        $params = $request->getQueryParams();
        $chat = is_string($params['chat'] ?? null) ? trim($params['chat']) : '';
        $id = isset($params['id']) ? (int) $params['id'] : 0;
        if ($chat === '' || $id <= 0) {
            return $response->withStatus(400);
        }

        return BrowserDownload::stream($response, function () use ($chat, $id): void {
            ($this->clientFactory)()->previewToBrowser($chat, $id);
        });
    }

    /** Selected media of a chat as one ZIP archive: GET /download-zip?chat=&ids=12,15,20 */
    public function downloadZip(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $this->redirect($response, '/login');
        }

        $params = $request->getQueryParams();
        $chat = is_string($params['chat'] ?? null) ? trim($params['chat']) : '';
        $ids = ZipDownload::parseIds($params['ids'] ?? null);
        if ($chat === '' || $ids === null) {
            $response->getBody()->write(sprintf('Invalid request: give a chat and 1 to %d message IDs.', ZipDownload::MAX_FILES));
            return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
        }

        // The page polls /api/zip-progress with the ID it chose for this download.
        $progressId = $params['progress'] ?? null;
        $progress = ZipProgress::isValidId($progressId)
            ? ZipProgress::start($this->temporaryDirectory, (string) $progressId, session_id() ?: '', count($ids))
            : null;

        return BrowserDownload::stream($response, function () use ($chat, $ids, $progress): void {
            $client = ($this->clientFactory)();
            ZipDownload::send(
                ZipDownload::archiveName($chat),
                $ids,
                static fn (int $id, string $path, \Closure $onProgress): string => $client->downloadToPath($chat, $id, $path, $onProgress),
                $this->temporaryDirectory,
                $progress,
            );
        });
    }

    /** Progress of a ZIP download started by this browser: GET /api/zip-progress?id= */
    public function zipProgress(Request $request, Response $response): Response
    {
        if (!$this->isLoggedIn()) {
            return $this->unauthorized($response);
        }
        $state = ZipProgress::read(
            $this->temporaryDirectory,
            (string) ($request->getQueryParams()['id'] ?? ''),
            session_id() ?: ''
        );

        // Not found yet: the download request may not have reached the server.
        return $state === null
            ? $this->json($response, ['error' => 'No such download.'], 404)
            : $this->json($response, $state);
    }

    private function isLoggedIn(): bool
    {
        if (($_SESSION['logged_in'] ?? false) === true) {
            return true;
        }
        if (($_SESSION['telegram_session_restored'] ?? false) !== true) {
            return false;
        }

        // The PHP session expired but the browser cookie still names a Telegram session:
        // trust it only if that session is still authorized.
        try {
            $authorized = ($this->clientFactory)()->isAuthorized();
        } catch (\Throwable $e) {
            // The session's worker may be starting or Telegram unreachable: keep the restore
            // pending so the next request checks again, instead of dropping a valid login.
            error_log('Could not check the restored Telegram session: ' . $e->getMessage());
            return false;
        }
        unset($_SESSION['telegram_session_restored']);
        if ($authorized) {
            $this->completeLogin();
        }

        return $authorized;
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function mediaItem(WebTelegramClient $client, string $chat, array $message): array
    {
        $media = is_array($message['media'] ?? null) ? $message['media'] : [];
        $rawType = is_string($media['_'] ?? null) ? $media['_'] : '';
        $messageId = (int) ($message['id'] ?? 0);
        $fileName = 'N/A';
        $fileSize = 0;
        if (isset($media['document']) && is_array($media['document'])) {
            $document = $media['document'];
            $fileSize = (int) ($document['size'] ?? 0);
            foreach ($document['attributes'] ?? [] as $attribute) {
                if (($attribute['_'] ?? '') === 'documentAttributeFilename') {
                    $fileName = (string) ($attribute['file_name'] ?? $fileName);
                    break;
                }
            }
        } elseif ($rawType === 'messageMediaPhoto') {
            $fileName = 'photo_' . $messageId . '.jpg';
            if (isset($media['photo']['sizes']) && is_array($media['photo']['sizes'])) {
                $sizes = $media['photo']['sizes'];
                $lastSize = end($sizes);
                if (is_array($lastSize)) {
                    $fileSize = (int) ($lastSize['size'] ?? 0);
                }
            }
        }

        $query = http_build_query(['chat' => $chat, 'id' => $messageId], '', '&', PHP_QUERY_RFC3986);
        $preview = MediaPreview::of($message);

        return [
            'id' => $messageId,
            'thumbnailUrl' => MediaThumbnail::pick($message) === null ? null : '/thumbnail?' . $query,
            'placeholder' => MediaThumbnail::placeholder($message),
            'date' => date('Y-m-d H:i:s', (int) ($message['date'] ?? 0)),
            'type' => MediaType::of($message),
            'name' => $fileName,
            'size' => $client->formatSize($fileSize),
            'downloadUrl' => '/download?' . $query,
            // Photos and videos the browser can show before they are downloaded.
            'preview' => $preview['kind'] ?? null,
            'previewUrl' => $preview === null ? null : '/preview?' . $query,
        ];
    }

    private function redirect(Response $response, string $path): Response
    {
        return $response->withHeader('Location', $path)->withStatus(302);
    }

    private function unauthorized(Response $response): Response
    {
        return $this->json($response, ['error' => 'Not logged in.'], 401);
    }

    /**
     * The decoded body of a JSON request, or null for any other content type. State-changing
     * endpoints only accept JSON: a cross-site form cannot send it without a CORS preflight,
     * which this app never allows.
     *
     * @return array<mixed>|null
     */
    private function jsonBody(Request $request): ?array
    {
        $contentType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($contentType !== 'application/json') {
            return null;
        }
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    /** @param array<string, mixed> $data */
    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function completeLogin(): void
    {
        $_SESSION['logged_in'] = true;
        // Also drops phone-code login data left by older versions of this app.
        unset(
            $_SESSION['step'],
            $_SESSION['phone'],
            $_SESSION['login_delivery_message'],
            $_SESSION['login_phone_code_hash'],
            $_SESSION['login_next_type'],
            $_SESSION['login_next_type_label'],
            $_SESSION['login_resend_at'],
            $_SESSION['login_password_step_manual'],
        );
    }
}
