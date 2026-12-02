<?php

declare(strict_types=1);

namespace claserre9;

/**
 * Progress of one ZIP download, shared between the request that builds the archive and the
 * requests of the page that polls it. Kept in a small JSON file named after an ID chosen by
 * the page, and readable only by the browser session that started the download.
 *
 * @phpstan-type State array{
 *     status: 'running'|'done'|'cancelled'|'failed',
 *     total: int,
 *     completed: int,
 *     failed: int,
 *     current: array{index: int, percent: float}|null,
 *     error: string,
 *     updatedAt: int
 * }
 */
final class ZipProgress
{
    /** Progress files older than this are deleted when a new download starts. */
    private const LIFETIME_SECONDS = 3600;

    /** At most this often while a media downloads, so polling does not cost a disk write per chunk. */
    private const WRITE_INTERVAL_SECONDS = 0.5;

    /** @var State */
    private array $state;
    private float $lastWrite = 0.0;

    private function __construct(
        private readonly string $file,
        private readonly string $owner,
        int $total,
    ) {
        $this->state = [
            'status' => 'running',
            'total' => $total,
            'completed' => 0,
            'failed' => 0,
            'current' => null,
            'error' => '',
            'updatedAt' => time(),
        ];
    }

    /** A progress ID chosen by the page: 32 hexadecimal characters. */
    public static function isValidId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1;
    }

    /** Starts tracking a download of $total media; also deletes the files of old downloads. */
    public static function start(string $directory, string $id, string $sessionId, int $total): self
    {
        if (!self::isValidId($id)) {
            throw new \InvalidArgumentException('Invalid progress ID.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the temporary download directory.');
        }
        foreach (glob($directory . '/progress-*.json') ?: [] as $old) {
            if ((int) @filemtime($old) < time() - self::LIFETIME_SECONDS) {
                @unlink($old);
            }
        }

        $progress = new self(self::path($directory, $id), self::ownerOf($sessionId), $total);
        $progress->write(true);

        return $progress;
    }

    /**
     * The progress of a download started by the same browser session, or null if there is none.
     *
     * @return State|null
     */
    public static function read(string $directory, string $id, string $sessionId): ?array
    {
        if (!self::isValidId($id)) {
            return null;
        }
        $contents = @file_get_contents(self::path($directory, $id));
        $data = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($data) || !is_array($data['state'] ?? null) || !hash_equals((string) ($data['owner'] ?? ''), self::ownerOf($sessionId))) {
            return null;
        }

        /** @var State */
        return $data['state'];
    }

    /** A media starts downloading ($index counts from 1). */
    public function fileStarted(int $index): void
    {
        $this->state['current'] = ['index' => $index, 'percent' => 0.0];
        $this->write(true);
    }

    /** Download progress of the current media, from 0 to 100. */
    public function fileProgress(float $percent): void
    {
        if ($this->state['current'] === null) {
            return;
        }
        $this->state['current']['percent'] = round(max(0.0, min(100.0, $percent)), 1);
        $this->write(false);
    }

    /** The current media is in the archive, or could not be downloaded. */
    public function fileFinished(bool $succeeded): void
    {
        $this->state['completed']++;
        if (!$succeeded) {
            $this->state['failed']++;
        }
        $this->state['current'] = null;
        $this->write(true);
    }

    /** @param 'done'|'cancelled'|'failed' $status */
    public function finish(string $status, string $error = ''): void
    {
        if ($this->state['status'] !== 'running') {
            return;
        }
        $this->state['status'] = $status;
        $this->state['error'] = $error;
        $this->state['current'] = null;
        $this->write(true);
    }

    private function write(bool $force): void
    {
        $now = microtime(true);
        if (!$force && $now - $this->lastWrite < self::WRITE_INTERVAL_SECONDS) {
            return;
        }
        $this->lastWrite = $now;
        $this->state['updatedAt'] = time();

        // Written then renamed, so a poll never reads a half-written file.
        $temporary = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, json_encode(['owner' => $this->owner, 'state' => $this->state], JSON_THROW_ON_ERROR)) !== false) {
            rename($temporary, $this->file);
        }
    }

    private static function path(string $directory, string $id): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'progress-' . $id . '.json';
    }

    /** The session ID itself is not stored: only a hash that proves the same browser asks. */
    private static function ownerOf(string $sessionId): string
    {
        return hash('sha256', 'zip-progress|' . $sessionId);
    }
}
