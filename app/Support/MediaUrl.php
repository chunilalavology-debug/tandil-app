<?php

namespace App\Support;

/**
 * Absolute /media URLs for any public-disk path (products, maintenance_photos, banners, …).
 * Thumbs reuse MediaThumbCache via ?w= on the Laravel /media route.
 */
final class MediaUrl
{
    public static function full(?string $imagePath): ?string
    {
        return PublicMedia::absoluteUrl($imagePath);
    }

    public static function thumb(?string $imagePath, int $width = 384): ?string
    {
        $full = self::full($imagePath);
        if ($full === null) {
            return null;
        }

        // Remote absolute URLs cannot use our /media?w= cache.
        if (preg_match('#^https?://#i', (string) $imagePath) === 1) {
            return $full;
        }

        $width = max(48, min(640, $width));
        $sep = str_contains($full, '?') ? '&' : '?';

        return $full.$sep.'w='.$width;
    }
}
