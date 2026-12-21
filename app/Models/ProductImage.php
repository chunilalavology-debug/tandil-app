<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class ProductImage extends Model
{
    use HasFactory;

    protected $appends = ['image_url'];

    protected $fillable = [
        'product_id',
        'image_path',
        'sort_order',
        'is_primary',
    ];

    /**
     * Get the product that owns the image.
     */
    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Exact relative disk path written by product create/update
     * (`$file->store('products', 'public')` → `products/….jpg`).
     * Same selection order as ProductCatalogWriter::syncProductPrimaryImage:
     * is_primary first, else lowest sort_order, else products.image fallback.
     */
    public static function storedPathForProduct(?\App\Models\Product $product): ?string
    {
        if ($product === null || ! $product->id) {
            return null;
        }

        $primary = static::query()
            ->where('product_id', $product->id)
            ->where('is_primary', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        if ($primary?->image_path) {
            return (string) $primary->image_path;
        }

        $first = static::query()
            ->where('product_id', $product->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        if ($first?->image_path) {
            return (string) $first->image_path;
        }

        $legacy = $product->getAttributes()['image'] ?? $product->image ?? null;

        return is_string($legacy) && trim($legacy) !== '' ? trim($legacy) : null;
    }

    /**
     * Absolute /media URL for the path actually stored on create/update.
     */
    public static function storedUrlForProduct(?\App\Models\Product $product): ?string
    {
        return self::buildFullUrl(self::storedPathForProduct($product));
    }

    /**
     * Build a full absolute image URL from path.
     * Prefers config('app.url') so admin/vendor apps never get localhost media hosts.
     */
    public static function buildFullUrl(?string $imagePath): ?string
    {
        if (! $imagePath || ! is_string($imagePath)) {
            return null;
        }

        $relative = \App\Support\PublicMedia::relativePath($imagePath);
        if ($relative === null) {
            return null;
        }

        // External absolute URL (CDN / third-party).
        if (preg_match('#^https?://#i', $relative) === 1) {
            return $relative;
        }

        if (! str_starts_with($relative, 'products/') && ! str_contains($relative, '/')) {
            $relative = 'products/'.$relative;
        } elseif (! str_starts_with($relative, 'products/')
            && ! str_starts_with($relative, 'maintenance_photos/')
            && ! str_starts_with($relative, 'banners/')
            && ! str_starts_with($relative, 'vendors/')
            && ! str_starts_with($relative, 'categories/')
            && ! str_starts_with($relative, 'services/')
            && ! str_starts_with($relative, 'cache/')
        ) {
            // Legacy bare product filenames already handled; leave other folders intact.
            if (! str_contains($relative, '/')) {
                $relative = 'products/'.$relative;
            }
        }

        $base = \App\Support\PublicMedia::baseUrl();
        $mediaPath = 'media/'.$relative;

        return $base !== '' ? ($base.'/'.$mediaPath) : asset($mediaPath);
    }

    /**
     * Small cart/list thumbnail URL (served via /media/{path}?w=… with on-disk cache).
     */
    public static function buildThumbUrl(?string $imagePath, int $width = 192): ?string
    {
        $full = self::buildFullUrl($imagePath);
        if ($full === null) {
            return null;
        }
        $width = max(48, min(640, $width));
        $sep = str_contains($full, '?') ? '&' : '?';

        return $full.$sep.'w='.$width;
    }

    /**
     * List/card URL (cached thumb). Use buildFullUrl() for zoom/detail.
     */
    public function getImageUrl()
    {
        return self::buildThumbUrl($this->image_path, 384) ?? self::buildFullUrl($this->image_path);
    }

    /**
     * Ensure URL uses clean /media/ path (no "storage" in URL; professional public path).
     */
    public static function normalizeStorageUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        if (str_contains($url, '/storage/')) {
            return str_replace('/storage/', '/media/', $url);
        }
        if (str_contains($url, '/app-storage/')) {
            return str_replace('/app-storage/', '/media/', $url);
        }
        return $url;
    }

    /**
     * Accessor for image URL.
     */
    public function getImageUrlAttribute()
    {
        return $this->getImageUrl();
    }

    /**
     * Return unique images by image_path (first occurrence wins, order preserved).
     * Use in API responses so duplicate DB rows (e.g. from old bug) don't return duplicate images.
     */
    public static function uniqueByPath($images): array
    {
        if ($images === null) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach ($images as $img) {
            $path = $img->image_path ?? '';
            if ($path !== '' && ! isset($seen[$path])) {
                $seen[$path] = true;
                $out[] = $img;
            }
        }
        return $out;
    }

    /**
     * Return deduplicated images as API-ready array (no duplication, full image_url for each).
     */
    public static function toApiImagesArray($images): array
    {
        $unique = self::uniqueByPath($images);
        $out = [];
        foreach ($unique as $img) {
            $out[] = [
                'id' => $img->id,
                'image_path' => $img->image_path,
                'image_url' => self::buildFullUrl($img->image_path),
                'sort_order' => (int) $img->sort_order,
                'is_primary' => (bool) $img->is_primary,
            ];
        }
        return $out;
    }
}
