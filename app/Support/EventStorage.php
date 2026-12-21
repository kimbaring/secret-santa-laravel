<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

class EventStorage
{
    /** @var array<int, string> */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'avif'];

    /** @var array<int, string> */
    public const AUDIO_EXTENSIONS = ['mp3', 'ogg', 'wav', 'm4a'];

    /**
     * Extract a local storage path relative to the `public` disk for event assets.
     * Returns null for empty strings, external URLs, or disallowed extensions.
     *
     * @param  array<int, string>  $allowedExtensions
     */
    public static function extractLocalEventFilePath(?string $url, array $allowedExtensions): ?string
    {
        $trimmed = trim((string) ($url ?? ''));
        if ($trimmed === '' || preg_match('#^https?://#i', $trimmed)) {
            return null;
        }

        $oldPath = (string) (parse_url($trimmed, PHP_URL_PATH) ?: '');
        if ($oldPath === '') {
            return null;
        }

        $extPattern = implode('|', array_map(static fn (string $ext): string => preg_quote($ext, '/'), $allowedExtensions));
        $fileRegex = "/^[A-Za-z0-9._-]+\\.({$extPattern})$/i";

        if (str_starts_with($oldPath, '/storage/events/')) {
            $file = substr($oldPath, strlen('/storage/events/'));

            return $file !== '' && preg_match($fileRegex, $file) ? "events/{$file}" : null;
        }

        foreach (['/api/events/files/', '/events/files/'] as $prefix) {
            if (str_starts_with($oldPath, $prefix)) {
                $file = ltrim(substr($oldPath, strlen($prefix)), '/');
                if (str_starts_with($file, 'events/')) {
                    $file = substr($file, strlen('events/'));
                }

                return $file !== '' && preg_match($fileRegex, $file) ? "events/{$file}" : null;
            }
        }

        return null;
    }

    /**
     * Delete a locally managed file on the `public` disk if it exists.
     *
     * @param  array<int, string>  $allowedExtensions
     */
    public static function deleteLocalEventFile(?string $url, array $allowedExtensions): void
    {
        $relativeOld = self::extractLocalEventFilePath($url, $allowedExtensions);
        if ($relativeOld !== null && Storage::disk('public')->exists($relativeOld)) {
            Storage::disk('public')->delete($relativeOld);
        }
    }
}
