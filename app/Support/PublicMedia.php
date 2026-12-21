<?php

namespace App\Support;

/**
 * Canonical absolute /media URLs for API responses.
 * Prefers config('app.url') so mobile clients never get localhost / internal hosts.
 */
final class PublicMedia
{
    public static function baseUrl(): string
    {
        $configured = rtrim((string) config('app.url', ''), '/');
        if ($configured !== '' && preg_match('#^https?://#i', $configured) === 1) {
            return $configured;
        }

        if (function_exists('request') && request() && request()->getHttpHost()) {
            return rtrim(request()->getSchemeAndHttpHost(), '/');
        }

        return $configured;
    }

    /**
     * Strip storage/media/public prefixes into a public-disk relative path.
     */
    public static function relativePath(?string $imagePath): ?string
    {
        if (! is_string($imagePath) || trim($imagePath) === '') {
            return null;
        }

        $path = trim(str_replace('\\', '/', $imagePath));

        // Absolute URL → keep external hosts; rewrite localhost / APP_URL media paths to relative.
        if (preg_match('#^https?://#i', $path) === 1) {
            if (preg_match('#^https?://(?:localhost|127\.0\.0\.1)(?::\d+)?/(.+)$#i', $path, $m) === 1) {
                $path = $m[1];
            } elseif (preg_match('#^https?://[^/]+/(storage|app-storage|media)/(.+)$#i', $path, $m) === 1) {
                $appHost = parse_url(self::baseUrl(), PHP_URL_HOST);
                $urlHost = parse_url($path, PHP_URL_HOST);
                if ($appHost && $urlHost && strcasecmp((string) $appHost, (string) $urlHost) === 0) {
                    $path = $m[2];
                } else {
                    // Foreign absolute URL — signal caller via special return handled by absoluteUrl().
                    return $imagePath;
                }
            } else {
                return $imagePath;
            }
        }

        $path = ltrim($path, '/');
        foreach (['storage/', 'app-storage/', 'public/', 'media/'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $path = substr($path, strlen($prefix));
            }
        }

        $path = ltrim($path, '/');

        return $path !== '' ? $path : null;
    }

    public static function absoluteUrl(?string $imagePath): ?string
    {
        if (! is_string($imagePath) || trim($imagePath) === '') {
            return null;
        }

        $relative = self::relativePath($imagePath);
        if ($relative === null) {
            return null;
        }

        // Still an absolute external URL.
        if (preg_match('#^https?://#i', $relative) === 1) {
            return $relative;
        }

        $base = self::baseUrl();
        $mediaPath = 'media/'.$relative;

        return $base !== '' ? ($base.'/'.$mediaPath) : asset($mediaPath);
    }
}
