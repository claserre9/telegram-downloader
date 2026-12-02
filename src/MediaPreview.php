<?php

declare(strict_types=1);

namespace claserre9;

/**
 * Which media the browser can show before they are downloaded: photos and common images, and
 * videos in the formats every browser plays. Other files can only be downloaded.
 */
final class MediaPreview
{
    /** Images that browsers display and that cannot run scripts (not SVG). */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Videos that browsers play. MP4 with a rarer codec (HEVC) may still fail: the page then offers the download. */
    private const VIDEO_TYPES = ['video/mp4', 'video/webm'];

    /**
     * @param array<string, mixed> $message
     * @return array{kind: 'image'|'video', mime: string}|null
     */
    public static function of(array $message): ?array
    {
        $media = is_array($message['media'] ?? null) ? $message['media'] : [];
        $type = $media['_'] ?? null;

        if ($type === 'messageMediaPhoto' && isset($media['photo'])) {
            return ['kind' => 'image', 'mime' => 'image/jpeg'];
        }
        if ($type !== 'messageMediaDocument' || !is_array($media['document'] ?? null)) {
            return null;
        }

        $mime = strtolower(trim(explode(';', (string) ($media['document']['mime_type'] ?? ''), 2)[0]));
        if (in_array($mime, self::IMAGE_TYPES, true)) {
            return ['kind' => 'image', 'mime' => $mime];
        }
        if (in_array($mime, self::VIDEO_TYPES, true)) {
            return ['kind' => 'video', 'mime' => $mime];
        }

        return null;
    }
}
