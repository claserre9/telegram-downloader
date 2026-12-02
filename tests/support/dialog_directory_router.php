<?php

declare(strict_types=1);

use claserre9\WebTelegramClient;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

class SimulatedDialogDirectoryWebTelegramClient extends WebTelegramClient
{
    public function __construct(int $apiId, string $apiHash, string $sessionPath)
    {
    }

    public function getConversations(): array
    {
        if (($_SESSION['simulate_dialog_error'] ?? false) === true) {
            throw new RuntimeException('Simulated Telegram connection failure.');
        }

        return [
            ['id' => -1001234567890, 'name' => 'Reloaded channel', 'type' => 'channel', 'username' => 'reloaded_channel'],
            ['id' => 501, 'name' => 'Reloaded conversation', 'type' => 'user', 'username' => 'reloaded_user'],
        ];
    }

    /** A minimal JPEG for message 707, nothing for 706, and a Telegram error for other messages. */
    public function thumbnail(string $chat, int $messageId): ?string
    {
        return match ($messageId) {
            707 => "\xFF\xD8\xFF\xE0" . str_repeat("\0", 16) . "\xFF\xD9",
            706 => null,
            default => throw new RuntimeException('Simulated thumbnail failure.'),
        };
    }

    /** Stands for MadelineProto, which streams the media inline with its real type. */
    public function previewToBrowser(string $chat, int $messageId): void
    {
        if ($messageId !== 707) {
            throw new RuntimeException('Message has no media payload');
        }
        header('Content-Type: video/mp4');
        header('Content-Disposition: inline');
        echo 'video bytes';
    }

    /** Message 707 is a video, 706 a photo; others fail like a deleted message. */
    public function downloadToPath(string $chat, int $messageId, string $path, ?callable $progress = null): string
    {
        return match ($messageId) {
            707 => (file_put_contents($path, 'video bytes') !== false ? '<video & clip>.mp4' : ''),
            706 => (file_put_contents($path, 'photo bytes') !== false ? 'photo_706.jpg' : ''),
            default => throw new RuntimeException('Message has no media payload'),
        };
    }

    public function getMedia(string $chat, string $type = '', int $offsetId = 0, int $limit = 20): array
    {
        if ($offsetId > 0) {
            return [];
        }

        return [
            [
                'id' => 707,
                'date' => 1700000000,
                'media' => [
                    '_' => 'messageMediaDocument',
                    'document' => [
                        'mime_type' => 'video/mp4',
                        'size' => 1048576,
                        'thumbs' => [
                            ['_' => 'photoStrippedSize', 'type' => 'i', 'bytes' => "\x01\x28\x1e" . 'preview'],
                            ['_' => 'photoSize', 'type' => 'm', 'w' => 320, 'h' => 240, 'size' => 4],
                        ],
                        'attributes' => [
                            ['_' => 'documentAttributeFilename', 'file_name' => '<video & clip>.mp4'],
                        ],
                    ],
                ],
            ],
            ['id' => 705, 'date' => 1700000002, 'message' => 'Plain text message'],
            [
                'id' => 704,
                'date' => 1700000003,
                'media' => ['_' => 'messageMediaWebPage', 'webpage' => ['url' => 'https://example.com']],
            ],
            [
                'id' => 706,
                'date' => 1700000001,
                'media' => [
                    '_' => 'messageMediaPhoto',
                    'photo' => ['sizes' => [['size' => 2048]]],
                ],
            ],
        ];
    }
}

$GLOBALS['telegramWebClientConstructor'] = static function (int $apiId, string $apiHash, string $sessionPath): WebTelegramClient {
    return new SimulatedDialogDirectoryWebTelegramClient($apiId, $apiHash, $sessionPath);
};

// Pass on index.php's "return false", which asks the built-in server to send a static file.
return require dirname(__DIR__, 2) . '/public/index.php';