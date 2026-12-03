<?php

namespace App\Support;

/**
 * Avoid 500 on admin pages when public/build/manifest.json exists but is invalid or assets are missing.
 */
final class SafeVite
{
    public static function shouldUseBundler(): bool
    {
        if (is_file(public_path('hot'))) {
            return true;
        }

        $manifestPath = public_path('build/manifest.json');
        if (! is_file($manifestPath)) {
            return false;
        }

        try {
            $json = file_get_contents($manifestPath);
            if ($json === false || trim($json) === '') {
                return false;
            }
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) && $decoded !== [];
        } catch (\Throwable) {
            return false;
        }
    }
}