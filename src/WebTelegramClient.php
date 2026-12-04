<?php

namespace claserre9;

use danog\MadelineProto\API;
use RuntimeException;
use Throwable;

class WebTelegramClient extends TelegramClient
{
    /**
     * @var bool Whether the Madeline instance has been started.
     */
    private bool $started = false;

    /**
     * Ensure the underlying Madeline instance is started once before any post-auth call.
     *
     * @return void
     * @throws RuntimeException If Madeline is not initialized.
     */
    private function ensureStarted(): void
    {
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }

        if ($this->started) {
            return;
        }

        $madeline->start();
        $this->started = true;
    }

    /**
     * Complete two-step verification after the QR code was scanned.
     *
     * @throws RuntimeException If Madeline is not initialized.
     * @throws Throwable If the password is rejected or login fails.
     */
    public function completePassword(#[\SensitiveParameter] string $password): void
    {
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }

        $madeline->complete2faLogin($password);
        if ($madeline->getAuthorization() !== API::LOGGED_IN) {
            throw new RuntimeException('Telegram authorization was not finalized.');
        }
        $this->ensureStarted();
    }

    /**
     * Start or poll a QR-code login.
     *
     * The QR code must be scanned from an official Telegram app (Settings → Devices → Link Desktop Device).
     * Telegram confirms the scan asynchronously, so callers poll this method until it stops returning "pending".
     *
     * @return array{status: 'pending', svg: string, expires_in: int}|array{status: 'logged_in'}|array{status: 'password'}
     * @throws RuntimeException If Madeline is not initialized or the login ends in an unsupported state.
     * @throws Throwable If Telegram rejects the request.
     */
    public function qrLogin(): array
    {
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }

        $this->abandonPendingCodeLogin();
        $qrCode = $madeline->getAuthorization() === API::NOT_LOGGED_IN ? $madeline->qrLogin() : null;
        if ($qrCode !== null) {
            return [
                'status' => 'pending',
                'svg' => $qrCode->getQRSvg(320, 2),
                'expires_in' => $qrCode->expiresIn(),
            ];
        }

        $state = $madeline->getAuthorization();
        if ($state === API::LOGGED_IN) {
            $this->ensureStarted();
            return ['status' => 'logged_in'];
        }
        if ($state === API::WAITING_PASSWORD) {
            return ['status' => 'password'];
        }

        throw new RuntimeException('Telegram did not return a QR login code.');
    }

    /**
     * Whether this browser's Telegram session is currently authorized.
     */
    public function isAuthorized(): bool
    {
        $madeline = $this->getMadeline();

        return $madeline !== null && $madeline->getAuthorization() === API::LOGGED_IN;
    }

    /**
     * Log out of Telegram and delete this browser's session files.
     *
     * The local files are removed even if Telegram cannot be reached, so the
     * session cannot be reused; the error is rethrown so the caller can report it.
     *
     * @throws Throwable If Telegram rejects or cannot process the logout.
     */
    public function logout(): void
    {
        $madeline = $this->getMadeline();
        try {
            // Revokes the authorization on Telegram's side and stops this session's worker process.
            $madeline?->logout();
        } finally {
            TelegramSessionPath::removeSessionDirectory($this->getSessionPath());
        }
    }

    /**
     * Fetch a list of messages from the given chat, optionally filtered by media type.
     *
     * @param string $chat The chat ID, username, or phone number.
     * @param string $type The media type filter (photo, video, document, audio).
     * @param int $offsetId The message ID from which to start fetching.
     * @param int $limit The maximum number of messages to fetch.
     * @return array<int, array<string, mixed>> The list of messages.
     * @throws \InvalidArgumentException If inputs are invalid.
     * @throws RuntimeException If Madeline is not initialized.
     * @throws Throwable If fetching fails.
     */
    public function getMedia(string $chat, string $type = '', int $offsetId = 0, int $limit = 20): array
    {
        $chat = trim($chat);
        if (empty($chat)) {
            throw new \InvalidArgumentException('Chat identifier cannot be empty.');
        }

        if ($limit <= 0 || $limit > 100) {
            $limit = 20;
        }

        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }
        $this->ensureStarted();

        // Resolve the peer from MadelineProto's local cache. getPwrChat would also fetch the full
        // member list and is rate-limited by Telegram (waits of 30 s after a few calls).
        $madeline->getInfo($chat);

        $filter = MediaType::searchFilter($type);
        if ($filter !== null) {
            /** @var array{messages: array<int, array<string, mixed>>} $result */
            /** @phpstan-ignore-next-line */
            $result = $madeline->messages->search([
                'peer' => $chat,
                'q' => '',
                'filter' => $filter,
                'min_date' => 0,
                'max_date' => 0,
                'offset_id' => $offsetId,
                'add_offset' => 0,
                'limit' => $limit,
                'max_id' => 0,
                'min_id' => 0,
                'hash' => 0,
            ]);
        } else {
            /** @var array{messages: array<int, array<string, mixed>>} $result */
            $result = $madeline->messages->getHistory([
                'peer' => $chat,
                'offset_id' => $offsetId,
                'limit' => $limit,
            ]);
        }

        return $result['messages'];
    }

    /**
     * Retrieve all conversations from the main and archived Telegram folders.
     *
     * @return list<array{id: int|string, name: string, type: string, username: string}>
     * @throws RuntimeException If Madeline is not initialized or pagination cannot advance.
     * @throws Throwable If fetching dialogs fails.
     */
    public function getConversations(): array
    {
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }
        $this->ensureStarted();

        return DialogDirectory::fetchAll(
            static function (int $folderId, int $offsetDate, int $offsetId, int|array|string $offsetPeer, int $limit) use ($madeline): array {
                /** @var array<string, mixed> $result */
                $result = $madeline->messages->getDialogs(
                    exclude_pinned: $offsetId !== 0,
                    folder_id: $folderId,
                    offset_date: $offsetDate,
                    offset_id: $offsetId,
                    offset_peer: $offsetPeer,
                    limit: $limit,
                    hash: []
                );

                return $result;
            },
            static fn(mixed $peer): array => $madeline->getInfo($peer),
            100,
            static fn(array $message): int => $madeline->getInfo($message, \danog\MadelineProto\API::INFO_TYPE_ID)
        );
    }

    /**
     * Formats a byte size into a human-readable string.
     *
     * @param int $bytes The number of bytes.
     * @param int $precision The number of decimal places.
     * @return string The formatted size.
     */
    public function formatSize(int $bytes, int $precision = 2): string
    {
        return FileSize::format($bytes, $precision);
    }

    /**
     * Download the media of a specific message to the browser.
     *
     * @param string $chat The chat ID, username, or phone number.
     * @param int $messageId The ID of the message containing the media.
     * @return void
     * @throws \InvalidArgumentException If inputs are invalid.
     * @throws RuntimeException If Madeline is not initialized or if the message has no media.
     * @throws Throwable If download fails.
     */
    public function downloadToBrowser(string $chat, int $messageId): void
    {
        $chat = trim($chat);
        if (empty($chat)) {
            throw new \InvalidArgumentException('Chat identifier cannot be empty.');
        }
        if ($messageId <= 0) {
            throw new \InvalidArgumentException('Invalid message ID.');
        }

        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }
        $message = $this->findMediaMessage($chat, $messageId);
        ['name' => $name, 'size' => $size] = self::fileOf($message);

        // An octet-stream MIME type makes MadelineProto use Content-Disposition: attachment.
        $madeline->downloadToBrowser($message, null, $size, $name, 'application/octet-stream');
    }

    /**
     * Stream a photo, video or audio file to the browser so it is shown or played in the page rather
     * than saved. Range requests are supported, so a video or song starts playing at once and can be sought.
     *
     * @throws \InvalidArgumentException If inputs are invalid or the media cannot be previewed.
     * @throws RuntimeException If Madeline is not initialized or the message has no media.
     * @throws Throwable If the download fails.
     */
    public function previewToBrowser(string $chat, int $messageId): void
    {
        $chat = trim($chat);
        if ($chat === '' || $messageId <= 0) {
            throw new \InvalidArgumentException('Invalid chat or message ID.');
        }
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }

        $message = $this->findMediaMessage($chat, $messageId);
        $preview = MediaPreview::of($message);
        if ($preview === null) {
            throw new \InvalidArgumentException('This media cannot be previewed: download it instead.');
        }
        ['name' => $name, 'size' => $size] = self::fileOf($message);

        // With its real MIME type, MadelineProto serves the media inline (images, videos, audio), in a sandbox.
        $madeline->downloadToBrowser($message, null, $size, $name, $preview['mime']);
    }

    /**
     * Download a message's media to a file on the server, for the ZIP of selected media.
     *
     * @param (callable(float): void)|null $progress Receives the download progress, from 0 to 100.
     * @return string The media's file name.
     * @throws \InvalidArgumentException If inputs are invalid.
     * @throws RuntimeException If Madeline is not initialized or the message has no media.
     * @throws Throwable If the download fails.
     */
    public function downloadToPath(string $chat, int $messageId, string $path, ?callable $progress = null): string
    {
        $chat = trim($chat);
        if ($chat === '' || $messageId <= 0) {
            throw new \InvalidArgumentException('Invalid chat or message ID.');
        }
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }

        $message = $this->findMediaMessage($chat, $messageId);
        $madeline->downloadToFile(
            $message,
            $path,
            $progress === null ? null : static function (float $percent) use ($progress): void {
                $progress($percent);
            },
        );

        return self::fileOf($message)['name'] ?? 'file_' . $messageId;
    }

    /**
     * File name and size of a message's media, when Telegram gives them.
     *
     * @param array<string, mixed> $message
     * @return array{name: ?string, size: ?int}
     */
    private static function fileOf(array $message): array
    {
        $media = is_array($message['media'] ?? null) ? $message['media'] : [];
        if (isset($media['document']) && is_array($media['document'])) {
            $name = null;
            foreach ($media['document']['attributes'] ?? [] as $attribute) {
                if (($attribute['_'] ?? '') === 'documentAttributeFilename') {
                    $name = (string) $attribute['file_name'];
                    break;
                }
            }
            return ['name' => $name, 'size' => isset($media['document']['size']) ? (int) $media['document']['size'] : null];
        }
        if (isset($media['photo'])) {
            return ['name' => 'photo_' . (int) ($message['id'] ?? 0) . '.jpg', 'size' => null];
        }

        return ['name' => null, 'size' => null];
    }

    /**
     * The JPEG thumbnail of a message's media, or null if Telegram has none (audio, most files).
     *
     * @throws \InvalidArgumentException If inputs are invalid.
     * @throws RuntimeException If Madeline is not initialized or the message has no media.
     * @throws Throwable If the download fails.
     */
    public function thumbnail(string $chat, int $messageId): ?string
    {
        $chat = trim($chat);
        if ($chat === '' || $messageId <= 0) {
            throw new \InvalidArgumentException('Invalid chat or message ID.');
        }
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }

        $message = $this->findMediaMessage($chat, $messageId);
        $thumbnail = MediaThumbnail::pick($message);
        if ($thumbnail === null) {
            return null;
        }

        $file = tempnam(sys_get_temp_dir(), 'tg-thumb-');
        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file for the thumbnail.');
        }
        try {
            $madeline->downloadToFile(MediaThumbnail::downloadInfo($madeline->getDownloadInfo($message), $thumbnail), $file);
            $jpeg = file_get_contents($file);
        } finally {
            @unlink($file);
        }

        return $jpeg === false || $jpeg === '' ? null : $jpeg;
    }

    /**
     * Fetch one message of a chat and check that it carries media.
     *
     * @return array<string, mixed>
     * @throws RuntimeException If Madeline is not initialized or the message has no media.
     */
    private function findMediaMessage(string $chat, int $messageId): array
    {
        $madeline = $this->getMadeline();
        if (!$madeline) {
            throw new RuntimeException('Madeline not initialized');
        }
        $this->ensureStarted();

        // getInfo reads the local peer cache; channel messages are numbered per channel.
        $chatInfo = $madeline->getInfo($chat);
        if (in_array($chatInfo['type'], ['channel', 'supergroup'], true)) {
            /** @var array{messages: array<int, array<string, mixed>>} $res */
            $res = $madeline->channels->getMessages([
                'channel' => $chat,
                'id' => [$messageId],
            ]);
        } else {
            /** @var array{messages: array<int, array<string, mixed>>} $res */
            /** @phpstan-ignore-next-line */
            $res = $madeline->messages->getMessages([
                'id' => [$messageId],
            ]);
        }

        foreach ($res['messages'] as $msg) {
            if (($msg['_'] ?? '') !== 'messageEmpty' && isset($msg['media'])) {
                return $msg;
            }
        }

        throw new RuntimeException('Message has no media payload');
    }
}
