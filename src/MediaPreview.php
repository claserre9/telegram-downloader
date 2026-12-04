<?php

declare(strict_types=1);

namespace claserre9;

/**
 * Which media the browser can show or play before they are downloaded: photos and common images,
 * videos in the formats every browser plays, and audio (music, voice messages). Other files can
 * only be downloaded.
 */
final class MediaPreview
{
    /** Images that browsers display and that cannot run scripts (not SVG). */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Videos that browsers play. MP4 with a rarer codec (HEVC) may still fail: the page then offers the download. */
    private const VIDEO_TYPES = ['video/mp4', 'video/webm'];

    /**
     * Audio that browsers play, with the type they are served as: some senders use older names.
     * Safari may not play Ogg (voice messages) or FLAC: the page then offers the download.
     */
    private const AUDIO_TYPES = [
        'audio/mpeg' => 'audio/mpeg',
        'audio/mp3' => 'audio/mpeg',
        'audio/mp4' => 'audio/mp4',
        'audio/m4a' => 'audio/mp4',
        'audio/x-m4a' => 'audio/mp4',
        'audio/aac' => 'audio/aac',
        'audio/ogg' => 'audio/ogg',
        'audio/opus' => 'audio/ogg',
        'audio/webm' => 'audio/webm',
        'audio/wav' => 'audio/wav',
        'audio/x-wav' => 'audio/wav',
        'audio/wave' => 'audio/wav',
        'audio/flac' => 'audio/flac',
        'audio/x-flac' => 'audio/flac',
    ];

    /**
     * @param array<string, mixed> $message
     * @return array{kind: 'image'|'video'|'audio', mime: string}|null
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
        if (isset(self::AUDIO_TYPES[$mime])) {
            return ['kind' => 'audio', 'mime' => self::AUDIO_TYPES[$mime]];
        }

        return null;
    }
}
