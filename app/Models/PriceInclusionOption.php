<?php

namespace App\Models;

use App\Support\PriceInclusionCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PriceInclusionOption extends Model
{
    protected $fillable = [
        'key',
        'label',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => PriceInclusionCatalog::flushCache());
        static::deleted(fn () => PriceInclusionCatalog::flushCache());
    }

    public static function generateUniqueKey(string $label, ?string $preferred = null): string
    {
        $base = Str::slug($preferred !== null && trim($preferred) !== '' ? $preferred : $label, '_');
        if ($base === '') {
            $base = 'inclusion';
        }
        $key = Str::limit($base, 64, '');
        $candidate = $key;
        $n = 2;
        while (static::query()->where('key', $candidate)->exists()) {
            $suffix = '_'.$n;
            $candidate = Str::limit($key, 64 - strlen($suffix), '').$suffix;
            $n++;
        }

        return $candidate;
    }
}