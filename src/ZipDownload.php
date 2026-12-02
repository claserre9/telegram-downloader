<?php

declare(strict_types=1);

namespace claserre9;

use Closure;
use Throwable;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Streams several Telegram media to the browser as one ZIP archive.
 *
 * Each media is downloaded to a temporary file, added to the archive, then deleted: the server
 * never holds more than one media at a time. Media are stored without compression (photos and
 * videos are already compressed), and ZIP64 lifts the 4 GB limit. A media that cannot be
 * downloaded does not stop the archive: it is listed in an errors.txt file at its end.
 */
final class ZipDownload
{
    /** The most media one archive may hold, so that one request cannot keep a worker busy forever. */
    public const MAX_FILES = 100;

    /**
     * Parses the comma-separated message IDs of a request: positive, without duplicates, in order.
     *
     * @return list<int>|null Null when the list is empty, invalid or too long.
     */
    public static function parseIds(mixed $ids): ?array
    {
        if (!is_string($ids) || trim($ids) === '') {
            return null;
        }
        $parsed = [];
        foreach (explode(',', $ids) as $id) {
            $id = filter_var(trim($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                return null;
            }
            $parsed[$id] = $id;
        }

        return count($parsed) > self::MAX_FILES ? null : array_values($parsed);
    }

    /** The archive's file name: telegram-<chat>.zip, with only safe characters. */
    public static function archiveName(string $chat): string
    {
        $chat = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', ltrim(trim($chat), '@')), '_');

        return 'telegram-' . ($chat === '' ? 'media' : $chat) . '.zip';
    }

    /**
     * Sends the HTTP headers then the archive to PHP output.
     *
     * @param list<int> $ids
     * @param Closure(int, string, Closure(float): void): string $download Downloads a message's media to the
     *     given path, reporting its progress from 0 to 100, and returns its file name.
     * @param resource|null $output Where the archive is written (default: PHP output).
     */
    public static function send(
        string $archiveName,
        array $ids,
        Closure $download,
        string $temporaryDirectory,
        ?ZipProgress $progress = null,
        $output = null,
    ): void {
        if (!is_dir($temporaryDirectory) && !mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
            throw new \RuntimeException('Cannot create the temporary download directory.');
        }

        $sendHeaders = $output === null;
        if ($sendHeaders && !headers_sent()) {
            // Sent right away, so the browser starts the download while the first media is fetched.
            header('Content-Type: application/zip');
            header("Content-Disposition: attachment; filename=\"$archiveName\"");
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            flush();
        }

        $zip = new ZipStream(
            // Null writes to PHP output.
            outputStream: $output,
            defaultCompressionMethod: CompressionMethod::STORE,
            enableZip64: true,
            sendHttpHeaders: false,
            flushOutput: $sendHeaders,
        );

        // PHP stops the script when the browser cancels the download: delete the media being
        // fetched, and tell the page the download stopped.
        /** @var string|false|null $file */
        $file = null;
        register_shutdown_function(static function () use (&$file, $progress): void {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
            $progress?->finish('cancelled');
        });

        try {
            $used = [];
            $errors = [];
            $onProgress = static function (float $percent) use ($progress): void {
                $progress?->fileProgress($percent);
            };
            foreach ($ids as $index => $id) {
                if ($sendHeaders && connection_aborted() === 1) {
                    $progress?->finish('cancelled');
                    return;
                }
                $file = tempnam($temporaryDirectory, 'tg-zip-');
                if ($file === false) {
                    throw new \RuntimeException('Cannot create a temporary file for the download.');
                }
                $progress?->fileStarted($index + 1);
                $succeeded = false;
                try {
                    $name = self::uniqueName(MediaDownloader::safeFileName($download($id, $file, $onProgress)), $used);
                    $zip->addFileFromPath(fileName: $name, path: $file);
                    $succeeded = true;
                } catch (Throwable $e) {
                    $errors[] = "Message $id: " . $e->getMessage();
                } finally {
                    if (is_file($file)) {
                        unlink($file);
                    }
                    $file = null;
                    $progress?->fileFinished($succeeded);
                }
            }

            if ($errors !== []) {
                $zip->addFile(
                    fileName: self::uniqueName('errors.txt', $used),
                    data: "These media could not be downloaded:\n" . implode("\n", $errors) . "\n",
                );
            }
            $zip->finish();
            $progress?->finish('done');
        } catch (Throwable $e) {
            $progress?->finish('failed', $e->getMessage());
            throw $e;
        }
    }

    /**
     * The name itself, or "name (2).ext", "name (3).ext"… when an earlier file already uses it.
     *
     * @param array<string, true> $used Lower-case names already in the archive; updated.
     */
    private static function uniqueName(string $name, array &$used): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        $candidate = $name;
        for ($number = 2; isset($used[mb_strtolower($candidate)]); $number++) {
            $candidate = $base . " ($number)" . ($extension === '' ? '' : ".$extension");
        }
        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }
}
