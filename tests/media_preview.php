<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use claserre9\MediaPreview;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$document = static fn (string $mime): array => ['media' => ['_' => 'messageMediaDocument', 'document' => ['mime_type' => $mime]]];

$assert(MediaPreview::of(['media' => ['_' => 'messageMediaPhoto', 'photo' => ['id' => 1]]]) === ['kind' => 'image', 'mime' => 'image/jpeg'], 'Photos should be previewed as JPEG images.');
$assert(MediaPreview::of($document('image/png')) === ['kind' => 'image', 'mime' => 'image/png'], 'PNG files should be previewed as images.');
$assert(MediaPreview::of($document('Video/MP4; codecs="avc1"')) === ['kind' => 'video', 'mime' => 'video/mp4'], 'MP4 videos should be previewed, whatever the case and parameters of their MIME type.');
$assert(MediaPreview::of($document('video/webm')) === ['kind' => 'video', 'mime' => 'video/webm'], 'WebM videos should be previewed.');
$assert(MediaPreview::of($document('audio/mpeg')) === ['kind' => 'audio', 'mime' => 'audio/mpeg'], 'MP3 files should be played.');
$assert(MediaPreview::of($document('audio/ogg')) === ['kind' => 'audio', 'mime' => 'audio/ogg'], 'Voice messages should be played.');
$assert(MediaPreview::of($document('Audio/X-M4A')) === ['kind' => 'audio', 'mime' => 'audio/mp4'], 'M4A files should be served with the standard audio/mp4 type.');
$assert(MediaPreview::of($document('audio/x-wav')) === ['kind' => 'audio', 'mime' => 'audio/wav'], 'WAV files should be served as audio/wav.');

foreach (['image/svg+xml', 'text/html', 'video/x-matroska', 'video/quicktime', 'audio/x-ms-wma', 'audio/midi', 'application/pdf', 'application/zip', ''] as $mime) {
    $assert(MediaPreview::of($document($mime)) === null, "A $mime file should only be downloaded.");
}
$assert(MediaPreview::of(['media' => ['_' => 'messageMediaWebPage']]) === null, 'Link previews should not be previewed.');
$assert(MediaPreview::of(['message' => 'text']) === null, 'Text messages should not be previewed.');
$assert(MediaPreview::of(['media' => ['_' => 'messageMediaPhoto']]) === null, 'A photo message without a photo should not be previewed.');

fwrite(STDOUT, "Media preview tests passed.\n");
