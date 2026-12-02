<?php

declare(strict_types=1);

use claserre9\DialogDirectory;

require __DIR__ . '/../vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$pages = [
    '0:0:0' => [
        'count' => 3,
        'dialogs' => [
            ['peer' => ['_' => 'peerUser', 'user_id' => 11], 'top_message' => 101],
            ['peer' => ['_' => 'peerChannel', 'channel_id' => 22], 'top_message' => 202],
        ],
        'messages' => [
            ['_' => 'message', 'id' => 101, 'date' => 300, 'peer_id' => ['_' => 'peerUser', 'user_id' => 11]],
            ['_' => 'message', 'id' => 202, 'date' => 200, 'peer_id' => ['_' => 'peerChannel', 'channel_id' => 22]],
        ],
    ],
    '0:200:202:-10022' => [
        'count' => 3,
        'dialogs' => [
            ['peer' => ['_' => 'peerChat', 'chat_id' => 33], 'top_message' => 303],
        ],
        'messages' => [
            ['_' => 'message', 'id' => 303, 'date' => 100, 'peer_id' => ['_' => 'peerChat', 'chat_id' => 33]],
        ],
    ],
    '1:0:0' => [
        'count' => 2,
        'dialogs' => [
            ['peer' => ['_' => 'peerChannel', 'channel_id' => 22], 'top_message' => 202],
            ['peer' => ['_' => 'peerUser', 'user_id' => 44], 'top_message' => 404],
        ],
        'messages' => [
            ['_' => 'message', 'id' => 202, 'date' => 200, 'peer_id' => ['_' => 'peerChannel', 'channel_id' => 22]],
            ['_' => 'message', 'id' => 404, 'date' => 400, 'peer_id' => ['_' => 'peerUser', 'user_id' => 44]],
        ],
    ],
];

$fetchPage = static function (int $folderId, int $offsetDate, int $offsetId, int|array|string $offsetPeer, int $limit) use ($pages): array {
    if ($limit !== 2) {
        throw new RuntimeException('The requested dialog batch size should be forwarded.');
    }

    $key = $folderId . ':' . $offsetDate . ':' . $offsetId;
    if ($offsetDate !== 0) {
        if (!is_int($offsetPeer) && !is_string($offsetPeer)) {
            throw new RuntimeException('The next page should receive a usable peer offset.');
        }
        $key .= ':' . (string) $offsetPeer;
    }

    return $pages[$key] ?? ['count' => 0, 'dialogs' => [], 'messages' => []];
};
$getInfo = static function (array $peer): array {
    return match ($peer['_']) {
        'peerUser' => $peer['user_id'] === 11
            ? ['bot_api_id' => 11, 'type' => 'user', 'User' => ['first_name' => 'Alice', 'last_name' => 'Ng']]
            : ['bot_api_id' => 44, 'type' => 'user', 'User' => ['first_name' => 'Bob']],
        'peerChannel' => ['bot_api_id' => -10022, 'type' => 'channel', 'Chat' => ['title' => 'Film Haitien']],
        'peerChat' => ['bot_api_id' => -33, 'type' => 'chat', 'Chat' => ['title' => 'Friends']],
        default => [],
    };
};

$dialogs = DialogDirectory::fetchAll($fetchPage, $getInfo, 2);
$assert(count($dialogs) === 4, 'Dialogs from both folders should be included and duplicates removed.');
$assert($dialogs[0]['name'] === 'Alice Ng', 'Private chat names should use the first and last name.');
$assert($dialogs[1]['id'] === -10022 && $dialogs[1]['type'] === 'channel', 'Channel IDs should be usable for media links.');
$assert($dialogs[2]['name'] === 'Friends', 'Group titles should be retained.');
$assert($dialogs[3]['name'] === 'Bob', 'Archived private chats should be included.');

$filtered = DialogDirectory::filterAndPaginate($dialogs, 'film', 1, 1);
$assert($filtered['total'] === 1 && $filtered['items'][0]['id'] === -10022, 'Search should match conversation names.');
$paged = DialogDirectory::filterAndPaginate($dialogs, '', 2, 2);
$assert($paged['total'] === 4 && $paged['pages'] === 2 && count($paged['items']) === 2, 'The directory should paginate by the requested page size.');
$clamped = DialogDirectory::filterAndPaginate($dialogs, '', 999, 2);
$assert($clamped['page'] === 2, 'Out-of-range pages should be clamped to the last page.');
$fallback = DialogDirectory::fetchAll(
    static fn(): array => ['count' => 1, 'dialogs' => [['peer' => ['_' => 'peerChannel', 'channel_id' => 77], 'top_message' => 1]], 'messages' => []],
    static fn(): array => []
);
$assert($fallback[0]['id'] === '-10077' && $fallback[0]['name'] === 'Chat -10077', 'Missing peer metadata should retain a usable fallback entry.');

$numericPages = [
    '0:0:0' => [
        'count' => 3,
        'dialogs' => [
            ['peer' => 501, 'top_message' => 77],
            ['peer' => ['_' => 'peerUser', 'user_id' => 501], 'top_message' => 77],
            ['peer' => -10022, 'top_message' => 77],
            ['_' => 'dialogFolder', 'folder_id' => 1],
        ],
        'messages' => [
            ['_' => 'message', 'id' => 77, 'date' => 300, 'peer_id' => 999, 'from_id' => 501, 'resolved_peer_id' => 501],
            ['_' => 'message', 'id' => 77, 'date' => 200, 'peer_id' => -10022, 'resolved_peer_id' => -10022],
        ],
    ],
    '0:200:77:-10022' => [
        'count' => 3,
        'dialogs' => [
            ['peer' => -33, 'top_message' => 88],
        ],
        'messages' => [
            ['_' => 'message', 'id' => 88, 'date' => 100, 'peer_id' => -33, 'resolved_peer_id' => -33],
        ],
    ],
    '1:0:0' => [
        'count' => 1,
        'dialogs' => [
            ['peer' => 88, 'top_message' => 99],
        ],
        'messages' => [
            ['_' => 'message', 'id' => 99, 'date' => 50, 'peer_id' => 88, 'resolved_peer_id' => 88],
        ],
    ],
];
$numericDialogs = DialogDirectory::fetchAll(
    static function (int $folderId, int $offsetDate, int $offsetId, int|array|string $offsetPeer, int $limit) use ($numericPages): array {
        $key = $folderId . ':' . $offsetDate . ':' . $offsetId;
        if ($offsetDate !== 0) {
            $key .= ':' . (string) $offsetPeer;
        }

        return $numericPages[$key] ?? ['count' => 0, 'dialogs' => [], 'messages' => []];
    },
    static function (mixed $peer): array {
        $id = is_array($peer)
            ? match ($peer['_'] ?? '') {
                'peerUser' => (string) ($peer['user_id'] ?? ''),
                'peerChat' => (string) ($peer['chat_id'] ?? ''),
                'peerChannel' => '-100' . (string) ($peer['channel_id'] ?? ''),
                default => '',
            }
            : (string) $peer;

        return match ($id) {
            '501' => ['bot_api_id' => 501, 'type' => 'user', 'User' => ['first_name' => 'Incoming User']],
            '-10022' => ['bot_api_id' => -10022, 'type' => 'channel', 'Chat' => ['title' => 'Numeric Channel']],
            '-33' => ['bot_api_id' => -33, 'type' => 'chat', 'Chat' => ['title' => 'Numeric Group']],
            '88' => ['bot_api_id' => 88, 'type' => 'user', 'User' => ['first_name' => 'Archived User']],
            default => [],
        };
    },
    2,
    static fn(array $message): int => (int) $message['resolved_peer_id']
);
$assert(count($numericDialogs) === 4, 'Numeric user, channel, group and archived peers should be normalized and paginated.');
$assert($numericDialogs[0]['id'] === 501 && $numericDialogs[0]['name'] === 'Incoming User', 'A private incoming message should resolve to its sender, not the current account.');
$assert($numericDialogs[1]['id'] === -10022 && $numericDialogs[1]['type'] === 'channel', 'Numeric channel peers should retain their Bot API ID and type.');
$assert($numericDialogs[2]['id'] === -33 && $numericDialogs[2]['name'] === 'Numeric Group', 'Numeric group peers should remain available after pagination.');
$assert($numericDialogs[3]['id'] === 88 && $numericDialogs[3]['name'] === 'Archived User', 'Numeric peers from the archived folder should also be listed.');
$metadataFailureFallback = DialogDirectory::fetchAll(
    static fn(): array => ['count' => 1, 'dialogs' => [['peer' => ['_' => 'peerUser', 'user_id' => 71], 'top_message' => 1]], 'messages' => []],
    static function (): array {
        throw new RuntimeException('Simulated getInfo failure.');
    }
);
$assert($metadataFailureFallback[0]['id'] === 71 && $metadataFailureFallback[0]['type'] === 'user', 'A metadata lookup failure should still leave a usable entry when its peer ID is known.');

$invalidResponseRejected = false;
try {
    DialogDirectory::fetchAll(static fn(): array => [], static fn(): array => []);
} catch (RuntimeException) {
    $invalidResponseRejected = true;
}
$assert($invalidResponseRejected, 'A Telegram response without a dialogs list should be reported as invalid, not as an empty directory.');

$cursorFallback = DialogDirectory::fetchAll(
    static function (int $folderId, int $offsetDate, int $offsetId, int|array|string $offsetPeer, int $limit): array {
        if ($folderId === 1) {
            return ['count' => 0, 'dialogs' => [], 'messages' => []];
        }
        if ($offsetDate === 0) {
            return [
                'count' => 5,
                'dialogs' => [
                    ['peer' => ['_' => 'peerUser', 'user_id' => 9], 'top_message' => 909],
                    ['peer' => ['_' => 'peerChannel', 'channel_id' => 22], 'top_message' => 202],
                ],
                'messages' => [['_' => 'message', 'id' => 909, 'date' => 90, 'peer_id' => ['_' => 'peerUser', 'user_id' => 9]]],
            ];
        }

        if ($offsetDate === 90 && $offsetId === 909 && $offsetPeer === 9) {
            return [
                'count' => 5,
                'dialogs' => [
                    ['peer' => ['_' => 'peerChannel', 'channel_id' => 22], 'top_message' => 202],
                    ['peer' => ['_' => 'peerUser', 'user_id' => 11], 'top_message' => 101],
                ],
                'messages' => [
                    ['_' => 'message', 'id' => 202, 'date' => 80, 'peer_id' => ['_' => 'peerChannel', 'channel_id' => 22]],
                    ['_' => 'message', 'id' => 101, 'date' => 70, 'peer_id' => ['_' => 'peerUser', 'user_id' => 11]],
                ],
            ];
        }

        if ($offsetDate === 70 && $offsetId === 101 && $offsetPeer === 11) {
            return [
                'count' => 5,
                'dialogs' => [
                    ['peer' => ['_' => 'peerUser', 'user_id' => 11], 'top_message' => 101],
                    ['peer' => ['_' => 'peerUser', 'user_id' => 12], 'top_message' => 121],
                ],
                'messages' => [
                    ['_' => 'message', 'id' => 101, 'date' => 70, 'peer_id' => ['_' => 'peerUser', 'user_id' => 11]],
                    ['_' => 'message', 'id' => 121, 'date' => 60, 'peer_id' => ['_' => 'peerUser', 'user_id' => 12]],
                ],
            ];
        }

        if ($offsetDate === 60 && $offsetId === 121 && $offsetPeer === 12) {
            return [
                'count' => 5,
                'dialogs' => [
                    ['peer' => ['_' => 'peerUser', 'user_id' => 12], 'top_message' => 121],
                    ['peer' => ['_' => 'peerChannel', 'channel_id' => 77], 'top_message' => 770],
                ],
                'messages' => [
                    ['_' => 'message', 'id' => 121, 'date' => 60, 'peer_id' => ['_' => 'peerUser', 'user_id' => 12]],
                    ['_' => 'message', 'id' => 770, 'date' => 50, 'peer_id' => ['_' => 'peerChannel', 'channel_id' => 77]],
                ],
            ];
        }

        throw new RuntimeException('Pagination should advance using the last usable dialog cursor.');
    },
    static fn(array $peer): array => match ($peer['_']) {
        'peerUser' => ['bot_api_id' => $peer['user_id'], 'type' => 'user'],
        'peerChannel' => ['bot_api_id' => '-100' . $peer['channel_id'], 'type' => 'channel'],
    },
    2
);
$assert(count($cursorFallback) === 5, 'Pagination should skip missing-message cursors and continue despite overlapping pages.');

$stalled = false;
try {
    DialogDirectory::fetchAll(
        static function (int $folderId, int $offsetDate, int $offsetId, int|array|string $offsetPeer, int $limit): array {
            if ($folderId !== 0 || $limit !== 1) {
                throw new RuntimeException('Unexpected folder or batch size while testing stalled pagination.');
            }
            if ($offsetDate === 0) {
                if ($offsetId !== 0 || $offsetPeer !== ['_' => 'inputPeerEmpty']) {
                    throw new RuntimeException('The first dialog page should use an empty offset.');
                }
            } elseif ($offsetDate !== 90 || $offsetId !== 909 || $offsetPeer !== 9) {
                throw new RuntimeException('The next dialog page should use the previous page cursor.');
            }

            return [
                'count' => 3,
                'dialogs' => [['peer' => ['_' => 'peerUser', 'user_id' => 9], 'top_message' => 909]],
                'messages' => [['_' => 'message', 'id' => 909, 'date' => 90, 'peer_id' => ['_' => 'peerUser', 'user_id' => 9]]],
            ];
        },
        static fn(): array => ['bot_api_id' => 9, 'type' => 'user', 'User' => ['first_name' => 'Stalled']],
        1
    );
} catch (RuntimeException) {
    $stalled = true;
}
$assert($stalled, 'A repeated Telegram page should stop with a pagination error instead of looping.');

$negativePage = DialogDirectory::filterAndPaginate($dialogs, '', -5, 2);
$assert($negativePage['page'] === 1, 'Negative page numbers should be clamped to the first page.');

$socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!is_resource($socket)) {
    throw new RuntimeException('An available local port should be reserved.');
}
$address = stream_socket_get_name($socket, false);
if ($address === false) {
    fclose($socket);
    throw new RuntimeException('The reserved local port should be available.');
}
fclose($socket);
$port = (int) substr((string) strrchr((string) $address, ':'), 1);
$sessionSavePath = session_save_path();
$sessionPathParts = explode(';', is_string($sessionSavePath) ? $sessionSavePath : '');
$sessionDirectory = end($sessionPathParts);
if (!is_string($sessionDirectory) || $sessionDirectory === '') {
    throw new RuntimeException('The PHP session directory should be available for the HTTP test.');
}
$sessionIds = [];
$seedSession = static function (array $dialogs, bool $simulateError = false, int $version = 2) use (&$sessionIds): string {
    $sessionId = 'dialogtest' . bin2hex(random_bytes(12));
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('A test session should start.');
    }
    $_SESSION = [
        'logged_in' => true,
        'dialogs' => $dialogs,
        'dialogs_version' => $version,
        'simulate_dialog_error' => $simulateError,
    ];
    session_write_close();
    $sessionIds[] = $sessionId;

    return $sessionId;
};
$serverEnvironment = getenv();
if (!is_array($serverEnvironment)) {
    $serverEnvironment = [];
}
$serverEnvironment['TELEGRAM_API_ID'] = '0';
$serverEnvironment['TELEGRAM_API_HASH'] = 'test-hash';
$server = proc_open(
    [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__) . '/public', __DIR__ . '/support/dialog_directory_router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
    $serverPipes,
    null,
    $serverEnvironment
);
if (!is_resource($server)) {
    throw new RuntimeException('The HTTP test server should start.');
}

try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $connection = @fsockopen('127.0.0.1', $port, $connectionErrorCode, $connectionErrorMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    $assert($ready, 'The HTTP server should accept requests.');
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
    file_get_contents('http://127.0.0.1:' . $port . '/api/dialogs', false, $context);
    $assert(isset($http_response_header[0]) && str_contains($http_response_header[0], '401'), 'The conversation directory should remain protected from unauthenticated requests.');

    /** @return array{0: string, 1: array<string, mixed>, 2: string} status line, decoded JSON, raw body */
    $apiRequest = static function (string $sessionId, string $path) use ($port): array {
        $context = stream_context_create([
            'http' => [
                'header' => 'Cookie: ' . session_name() . '=' . $sessionId,
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
        $body = $body === false ? '' : $body;
        $data = json_decode($body, true);

        return [$http_response_header[0] ?? '', is_array($data) ? $data : [], $body];
    };
    $names = static fn (array $directory): array => array_column($directory['items'] ?? [], 'name');

    [$emptyCacheStatus, $emptyCache] = $apiRequest($seedSession([], true), '/api/dialogs');
    $assert(str_contains($emptyCacheStatus, '200'), 'A Telegram loading error should still answer the authenticated directory request.');
    $assert(str_starts_with($emptyCache['error'] ?? '', 'Error loading conversations:'), 'The directory should report a failed conversation load.');
    $assert(($emptyCache['total'] ?? null) === 0, 'A failed conversation load should not list conversations.');

    [$cachedStatus, $cached] = $apiRequest($seedSession([
        ['id' => -10077, 'name' => 'Previously cached channel', 'type' => 'channel', 'username' => ''],
    ], true), '/api/dialogs');
    $assert(str_contains($cachedStatus, '200'), 'The directory should answer when a refresh fails but a previous snapshot exists.');
    $assert($names($cached) === ['Previously cached channel'], 'A failed refresh should preserve the previous conversation snapshot.');
    $assert(str_starts_with($cached['error'] ?? '', 'Error loading conversations:'), 'A failed refresh should report its error alongside the previous snapshot.');

    [$reloadedStatus, $reloaded] = $apiRequest($seedSession([]), '/api/dialogs');
    $assert(str_contains($reloadedStatus, '200'), 'An outdated empty cache should be refreshed successfully.');
    $assert(in_array('Reloaded channel', $names($reloaded), true), 'The directory should list conversations returned by the refreshed directory.');
    $assert(($reloaded['items'][0]['id'] ?? null) === '-1001234567890', 'Conversation IDs should be sent as strings so large channel IDs survive JavaScript.');
    $assert(($reloaded['error'] ?? null) === '', 'A successful load should not report an error.');

    $presentationDialogs = [];
    for ($index = 1; $index <= 26; $index++) {
        $presentationDialogs[] = [
            'id' => 1000 + $index,
            'name' => $index === 1 ? '<img src=x onerror=alert(1)> Paged conversation 1' : 'Paged conversation ' . $index,
            'type' => $index % 2 === 0 ? 'group' : 'channel',
            'username' => $index === 1 ? 'sample_channel' : '',
        ];
    }
    $presentationSession = $seedSession($presentationDialogs, false, 3);
    [$firstPageStatus, $firstPage, $firstPageRaw] = $apiRequest($presentationSession, '/api/dialogs?q=Paged');
    $assert(str_contains($firstPageStatus, '200'), 'A filtered conversation list should load successfully.');
    $assert(($firstPage['page'] ?? null) === 1 && ($firstPage['pages'] ?? null) === 2 && ($firstPage['total'] ?? null) === 26, 'The directory should report its current page and total pages.');
    $assert(($firstPage['query'] ?? null) === 'Paged', 'The directory should echo the search query.');
    $assert(($firstPage['items'][0]['name'] ?? null) === '<img src=x onerror=alert(1)> Paged conversation 1', 'Conversation names should be sent as data, unchanged (React escapes them).');
    $assert(($firstPage['items'][0]['username'] ?? null) === 'sample_channel', 'Conversation usernames should be included.');
    $assert(str_contains($firstPageRaw, '"name":"<img'), 'The API should send JSON, not HTML.');

    [, $secondPage] = $apiRequest($presentationSession, '/api/dialogs?q=Paged&page=2');
    $assert(($secondPage['page'] ?? null) === 2, 'The next conversation page should report its page number.');
    $assert(in_array('Paged conversation 26', $names($secondPage), true), 'The final conversation should appear on the second page.');

    [, $noMatches] = $apiRequest($presentationSession, '/api/dialogs?q=NotFound');
    $assert(($noMatches['total'] ?? null) === 0 && ($noMatches['error'] ?? null) === '', 'A search with no results should be an empty, successful result.');

    [$mediaStatus, $media] = $apiRequest($presentationSession, '/api/media?chat=%40sample%26channel&type=video');
    $mediaItems = $media['items'] ?? [];
    $assert(str_contains($mediaStatus, '200'), 'An authenticated media request should succeed.');
    $assert(($media['chat'] ?? null) === '@sample&channel' && ($media['type'] ?? null) === 'video', 'The media answer should echo the chat and type.');
    $assert(count($mediaItems) === 1 && ($mediaItems[0]['name'] ?? null) === '<video & clip>.mp4', 'Media filenames should be sent unchanged.');
    $assert(($mediaItems[0]['type'] ?? null) === 'video', 'Document MIME types should still be presented as videos.');
    $assert(($mediaItems[0]['downloadUrl'] ?? null) === '/download?chat=%40sample%26channel&id=707', 'Media download links should encode chat identifiers.');
    $assert(array_key_exists('nextOffset', $media) && $media['nextOffset'] === null, 'No older page should be offered once the history is exhausted.');

    [$allMediaStatus, $allMedia] = $apiRequest($presentationSession, '/api/media?chat=%40sample%26channel');
    $allIds = array_column($allMedia['items'] ?? [], 'id');
    sort($allIds);
    $assert(str_contains($allMediaStatus, '200') && $allIds === [706, 707], 'The unfiltered list should show the photo and the file, and not text messages or link previews.');
    $assert(in_array('photo_706.jpg', array_column($allMedia['items'] ?? [], 'name'), true), 'Photos should get a generated file name.');

    [$badTypeStatus, $badType] = $apiRequest($presentationSession, '/api/media?chat=%40sample%26channel&type=bogus');
    $assert(str_contains($badTypeStatus, '200') && ($badType['type'] ?? null) === '', 'An unknown media type should fall back to all media.');

    // Thumbnails: an image with a blurred placeholder when Telegram has one, an icon otherwise.
    $byId = array_column($allMedia['items'] ?? [], null, 'id');
    $assert(($byId[707]['thumbnailUrl'] ?? null) === '/thumbnail?chat=%40sample%26channel&id=707', 'Media with a thumbnail should link to it.');
    $assert(str_starts_with((string) ($byId[707]['placeholder'] ?? ''), 'data:image/jpeg;base64,'), 'The embedded preview should be sent to show while the thumbnail loads.');
    $assert(array_key_exists('thumbnailUrl', $byId[706] ?? []) && $byId[706]['thumbnailUrl'] === null && ($byId[706]['type'] ?? null) === 'photo', 'Media without a thumbnail should have no thumbnail link, so the page shows a type icon.');
    $thumbnailRequest = static function (string $sessionId, string $path) use ($port): array {
        $context = stream_context_create(['http' => [
            'header' => 'Cookie: ' . session_name() . '=' . $sessionId,
            'ignore_errors' => true,
            'timeout' => 5,
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
        $headers = [];
        foreach (array_slice($http_response_header ?? [], 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }
        return [$http_response_header[0] ?? '', $headers, $body === false ? '' : $body];
    };
    [$thumbStatus, $thumbHeaders, $thumbBody] = $thumbnailRequest($presentationSession, '/thumbnail?chat=%40sample%26channel&id=707');
    $assert(str_contains($thumbStatus, '200') && ($thumbHeaders['content-type'] ?? '') === 'image/jpeg' && str_starts_with($thumbBody, "\xFF\xD8"), 'The thumbnail route should return the JPEG.');
    $assert(str_contains($thumbHeaders['cache-control'] ?? '', 'private') && str_contains($thumbHeaders['cache-control'] ?? '', 'max-age='), 'Thumbnails should be cached privately by the browser.');
    [$noThumbStatus] = $thumbnailRequest($presentationSession, '/thumbnail?chat=%40sample%26channel&id=706');
    [$failedThumbStatus] = $thumbnailRequest($presentationSession, '/thumbnail?chat=%40sample%26channel&id=999');
    [$badThumbStatus] = $thumbnailRequest($presentationSession, '/thumbnail?chat=&id=707');
    $assert(str_contains($noThumbStatus, '404') && str_contains($failedThumbStatus, '404') && str_contains($badThumbStatus, '400'), 'Missing thumbnails, Telegram errors and bad requests should not return an image.');
    $anonymousSession = 'anonymous' . bin2hex(random_bytes(4));
    $sessionIds[] = $anonymousSession;
    [$anonymousThumbStatus] = $thumbnailRequest($anonymousSession, '/thumbnail?chat=%40sample%26channel&id=707');
    $assert(str_contains($anonymousThumbStatus, '401'), 'Thumbnails should require a logged-in browser.');

    // Previews: photos and videos are shown in the page before they are downloaded.
    $assert(($byId[707]['preview'] ?? null) === 'video' && ($byId[707]['previewUrl'] ?? null) === '/preview?chat=%40sample%26channel&id=707', 'An MP4 video should be previewable.');
    $assert(($byId[706]['preview'] ?? null) === 'image' && ($byId[706]['previewUrl'] ?? null) === '/preview?chat=%40sample%26channel&id=706', 'A photo should be previewable.');
    [$previewStatus, $previewHeaders, $previewBody] = $thumbnailRequest($presentationSession, '/preview?chat=%40sample%26channel&id=707');
    $assert(str_contains($previewStatus, '200') && ($previewHeaders['content-type'] ?? '') === 'video/mp4' && $previewBody === 'video bytes', 'The preview route should stream the media.');
    [$failedPreviewStatus] = $thumbnailRequest($presentationSession, '/preview?chat=%40sample%26channel&id=999');
    $assert(str_contains($failedPreviewStatus, '500'), 'A preview that fails before streaming should be an error.');
    foreach (['/preview?chat=&id=707', '/preview?chat=x&id=0', '/preview?chat=x'] as $badPreview) {
        [$badPreviewStatus] = $thumbnailRequest($presentationSession, $badPreview);
        $assert(str_contains($badPreviewStatus, '400'), 'An invalid preview request should be refused: ' . $badPreview);
    }
    [$anonymousPreviewStatus] = $thumbnailRequest($anonymousSession, '/preview?chat=x&id=707');
    $assert(str_contains($anonymousPreviewStatus, '401'), 'Previews should require a logged-in browser.');

    // Selected media as one ZIP archive.
    $progressId = bin2hex(random_bytes(16));
    [$zipStatus, $zipHeaders, $zipBody] = $thumbnailRequest($presentationSession, '/download-zip?chat=%40sample%26channel&ids=707,706,999&progress=' . $progressId);
    $assert(str_contains($zipStatus, '200') && ($zipHeaders['content-type'] ?? '') === 'application/zip', 'Selected media should download as a ZIP archive.');
    $assert(($zipHeaders['content-disposition'] ?? '') === 'attachment; filename="telegram-sample_channel.zip"', 'The archive should be named after the chat.');
    $zipFile = tempnam(sys_get_temp_dir(), 'dialog-zip-test-');
    file_put_contents($zipFile, $zipBody);
    $zip = new ZipArchive();
    $assert($zip->open($zipFile) === true, 'The downloaded archive should be a valid ZIP file.');
    // ZipStream replaces characters that Windows does not allow in file names (< > : " | ? *).
    $assert($zip->getFromName('_video & clip_.mp4') === 'video bytes' && $zip->getFromName('photo_706.jpg') === 'photo bytes', 'The archive should contain each selected media.');
    $assert(str_contains((string) $zip->getFromName('errors.txt'), 'Message 999: Message has no media payload'), 'A media that cannot be downloaded should be listed in errors.txt.');
    $zip->close();
    unlink($zipFile);
    [$progressStatus, $progressState] = $apiRequest($presentationSession, '/api/zip-progress?id=' . $progressId);
    $assert(str_contains($progressStatus, '200') && ($progressState['status'] ?? null) === 'done', 'The page should see that the ZIP download finished.');
    $assert(($progressState['total'] ?? null) === 3 && ($progressState['completed'] ?? null) === 3 && ($progressState['failed'] ?? null) === 1, 'The progress should count every media and the failed one.');
    [$otherProgressStatus] = $apiRequest($seedSession([]), '/api/zip-progress?id=' . $progressId);
    $assert(str_contains($otherProgressStatus, '404'), 'Another browser must not see the progress of this download.');
    [$anonymousProgressStatus] = $apiRequest($anonymousSession, '/api/zip-progress?id=' . $progressId);
    $assert(str_contains($anonymousProgressStatus, '401'), 'Progress should require a logged-in browser.');
    @unlink(dirname(__DIR__) . '/downloads/.web-tmp/progress-' . $progressId . '.json');

    foreach (['/download-zip?chat=x', '/download-zip?ids=707', '/download-zip?chat=x&ids=abc', '/download-zip?chat=x&ids=' . implode(',', range(1, 101))] as $badZip) {
        [$badZipStatus] = $thumbnailRequest($presentationSession, $badZip);
        $assert(str_contains($badZipStatus, '400'), 'An invalid ZIP request should be refused: ' . $badZip);
    }
    [$anonymousZipStatus, $anonymousZipHeaders] = $thumbnailRequest($anonymousSession, '/download-zip?chat=x&ids=707');
    $assert(str_contains($anonymousZipStatus, '302') && ($anonymousZipHeaders['location'] ?? '') === '/login', 'ZIP downloads should require a logged-in browser.');

    [$noChatStatus, $noChat] = $apiRequest($presentationSession, '/api/media');
    $assert(str_contains($noChatStatus, '400') && ($noChat['error'] ?? null) === 'No chat selected.', 'A media request without a chat should be rejected.');
    [$anonymousMediaStatus] = $apiRequest($anonymousSession, '/api/media?chat=x');
    $assert(str_contains($anonymousMediaStatus, '401'), 'Media lists should require a logged-in browser.');
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach ($sessionIds as $sessionId) {
        $sessionFile = rtrim($sessionDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
        if (is_file($sessionFile)) {
            unlink($sessionFile);
        }
    }
}

fwrite(STDOUT, "Dialog directory tests passed.\n");
