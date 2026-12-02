<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use claserre9\ZipDownload;
use claserre9\ZipProgress;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// Message IDs from the query string.
$assert(ZipDownload::parseIds('12,15, 20') === [12, 15, 20], 'IDs should be parsed in order.');
$assert(ZipDownload::parseIds('7,7,3') === [7, 3], 'Duplicate IDs should be dropped.');
foreach ([null, '', '1,,2', '1,a', '0', '-4', '1.5', ['1']] as $invalid) {
    $assert(ZipDownload::parseIds($invalid) === null, 'Invalid IDs should be refused: ' . var_export($invalid, true));
}
$assert(count(ZipDownload::parseIds(implode(',', range(1, ZipDownload::MAX_FILES))) ?? []) === ZipDownload::MAX_FILES, 'The maximum number of media should be accepted.');
$assert(ZipDownload::parseIds(implode(',', range(1, ZipDownload::MAX_FILES + 1))) === null, 'Too many media should be refused.');

$assert(ZipDownload::archiveName('@my_channel') === 'telegram-my_channel.zip', 'The archive should be named after the chat.');
$assert(ZipDownload::archiveName('-1001234567890') === 'telegram--1001234567890.zip', 'Numeric chat IDs should be kept.');
$assert(ZipDownload::archiveName('../a"b c') === 'telegram-a_b_c.zip', 'Unsafe characters should be removed from the archive name.');
$assert(ZipDownload::archiveName('@') === 'telegram-media.zip', 'An empty chat should still give a name.');

// The archive: three media, two with the same name, one that fails.
$temporaryDirectory = sys_get_temp_dir() . '/zip-download-test-' . bin2hex(random_bytes(4));
$archive = tempnam(sys_get_temp_dir(), 'zip-download-test-');
$output = fopen($archive, 'wb');
$assert($output !== false, 'The test archive should be writable.');
$seenPaths = [];
$progressId = bin2hex(random_bytes(16));
$progress = ZipProgress::start($temporaryDirectory, $progressId, 'session-a', 4);
$started = ZipProgress::read($temporaryDirectory, $progressId, 'session-a');
$assert(($started['status'] ?? null) === 'running' && ($started['total'] ?? null) === 4 && ($started['completed'] ?? null) === 0, 'A started download should be running with nothing completed.');
$midway = null;
ZipDownload::send(
    'telegram-test.zip',
    [1, 2, 3, 4],
    static function (int $id, string $path, Closure $onProgress) use (&$seenPaths, &$midway, $temporaryDirectory, $progressId): string {
        $seenPaths[] = $path;
        if ($id === 2) {
            $onProgress(50.0);
            usleep(600000); // Past the write throttle, so the next report is written.
            $onProgress(62.5);
            $midway = ZipProgress::read($temporaryDirectory, $progressId, 'session-a');
        }
        if ($id === 3) {
            throw new RuntimeException('Simulated Telegram failure.');
        }
        file_put_contents($path, "media $id");
        return match ($id) {
            1, 2 => 'clip.mp4',
            default => '../secret',
        };
    },
    $temporaryDirectory,
    $progress,
    $output,
);
fclose($output);

$zip = new ZipArchive();
$assert($zip->open($archive) === true, 'The result should be a valid ZIP archive.');
$entries = [];
for ($index = 0; $index < $zip->numFiles; $index++) {
    $name = (string) $zip->getNameIndex($index);
    $entries[$name] = (string) $zip->getFromIndex($index);
}
$zip->close();
unlink($archive);

$assert(array_keys($entries) === ['clip.mp4', 'clip (2).mp4', '.._secret', 'errors.txt'], 'Entries should be the media, renamed when needed, then the errors: ' . implode(', ', array_keys($entries)));
$assert($entries['clip.mp4'] === 'media 1' && $entries['clip (2).mp4'] === 'media 2', 'Media with the same name should both be kept.');
$assert($entries['.._secret'] === 'media 4', 'File names from Telegram should not leave the archive root.');
$assert(str_contains($entries['errors.txt'], 'Message 3: Simulated Telegram failure.'), 'A failed media should be listed in errors.txt.');
$assert(count($seenPaths) === 4 && array_filter($seenPaths, 'file_exists') === [], 'Every temporary media file should be deleted.');

// Progress, as the page polls it.
$assert(($midway['status'] ?? null) === 'running' && ($midway['completed'] ?? null) === 1, 'Progress should count the media already in the archive.');
$assert(($midway['current'] ?? null) === ['index' => 2, 'percent' => 62.5], 'Progress should report the media being downloaded and its percentage.');
$finished = ZipProgress::read($temporaryDirectory, $progressId, 'session-a');
$assert(($finished['status'] ?? null) === 'done' && ($finished['completed'] ?? null) === 4 && ($finished['failed'] ?? null) === 1 && array_key_exists('current', $finished ?? []) && $finished['current'] === null, 'Finished progress should count every media and the failed one.');
$assert(ZipProgress::read($temporaryDirectory, $progressId, 'session-b') === null, 'Another browser session must not read the progress.');
$assert(ZipProgress::read($temporaryDirectory, '../' . $progressId, 'session-a') === null && !ZipProgress::isValidId('ABC'), 'Only well-formed progress IDs should be accepted.');
$assert(ZipProgress::read($temporaryDirectory, bin2hex(random_bytes(16)), 'session-a') === null, 'An unknown download should have no progress.');
$progressFile = $temporaryDirectory . '/progress-' . $progressId . '.json';
$assert(!str_contains((string) file_get_contents($progressFile), 'session-a'), 'The session ID itself should not be stored.');

// Old progress files are removed when a new download starts.
touch($progressFile, time() - 7200);
ZipProgress::start($temporaryDirectory, $newId = bin2hex(random_bytes(16)), 'session-a', 1);
$assert(!is_file($progressFile), 'Progress files older than an hour should be deleted.');
unlink($temporaryDirectory . '/progress-' . $newId . '.json');

$assert(is_dir($temporaryDirectory) && scandir($temporaryDirectory) === ['.', '..'], 'The temporary directory should be left empty.');
rmdir($temporaryDirectory);

fwrite(STDOUT, "ZIP download tests passed.\n");
