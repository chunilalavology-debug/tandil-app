<?php

namespace App\Support;

use App\Models\PriceInclusionOption;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-managed "Price includes" chips used on area-pricing screens (admin + vendor products).
 */
final class PriceInclusionCatalog
{
    private const CACHE_KEY = 'price_inclusion_options_active_v1';

    public static function tableReady(): bool
    {
        return Schema::hasTable('price_inclusion_options');
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<array{id: int, key: string, label: string, sort_order: int, is_active: bool}>
     */
    public static function activeItems(): array
    {
        if (! self::tableReady()) {
            return self::legacyAsItems();
        }

        return Cache::remember(self::CACHE_KEY, 3600, function () {
            return PriceInclusionOption::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (PriceInclusionOption $row) => [
                    'id' => (int) $row->id,
                    'key' => (string) $row->key,
                    'label' => (string) $row->label,
                    'sort_order' => (int) $row->sort_order,
                    'is_active' => (bool) $row->is_active,
                ])
                ->values()
                ->all();
        });
    }

    /**
     * @return list<string>
     */
    public static function activeKeys(): array
    {
        $keys = [];
        foreach (self::activeItems() as $item) {
            $keys[] = $item['key'];
        }

        return $keys !== [] ? $keys : ServiceAreaPricing::LEGACY_INCLUDE_KEYS;
    }

    /**
     * @return array<string, string>
     */
    public static function activeLabelsMap(): array
    {
        $map = [];
        foreach (self::activeItems() as $item) {
            $map[$item['key']] = $item['label'];
        }
        if ($map === []) {
            return ServiceAreaPricing::LEGACY_INCLUDE_LABELS;
        }

        return $map;
    }

    /**
     * @return array<string, bool>
     */
    public static function emptySelection(): array
    {
        return array_fill_keys(self::activeKeys(), false);
    }

    /**
     * @param  array<string, bool>|null  $selected
     * @return list<array{key: string, label: string, selected: bool}>
     */
    public static function buildOptions(?array $selected): array
    {
        $selected = is_array($selected) ? $selected : [];
        $labels = self::activeLabelsMap();
        $options = [];
        foreach (self::activeKeys() as $key) {
            $options[] = [
                'key' => $key,
                'label' => $labels[$key] ?? ucfirst(str_replace('_', ' ', $key)),
                'selected' => (bool) ($selected[$key] ?? false),
            ];
        }

        return $options;
    }

    /**
     * @param  mixed  $raw
     * @return array<string, bool>
     */
    public static function normalizeSelection(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        $out = self::emptySelection();
        if (! is_array($raw)) {
            return $out;
        }

        $isList = array_keys($raw) === range(0, count($raw) - 1);
        if ($isList) {
            $allowed = array_fill_keys(self::activeKeys(), true);
            foreach ($raw as $key) {
                $k = strtolower(trim((string) $key));
                if (isset($allowed[$k])) {
                    $out[$k] = true;
                }
            }

            return $out;
        }

        $allowed = array_fill_keys(self::activeKeys(), true);
        foreach ($raw as $key => $value) {
            $k = strtolower(trim((string) $key));
            if (! isset($allowed[$k])) {
                continue;
            }
            if (is_string($key) && str_starts_with($k, 'includes_')) {
                $k = substr($k, strlen('includes_'));
            }
            if (isset($allowed[$k])) {
                $out[$k] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, bool>|null  $includes
     * @return list<string>
     */
    public static function selectedLabels(?array $includes): array
    {
        if (! is_array($includes)) {
            return [];
        }
        $labels = self::activeLabelsMap();
        $legacy = ServiceAreaPricing::LEGACY_INCLUDE_LABELS;
        $result = [];
        foreach ($includes as $key => $on) {
            if (! $on) {
                continue;
            }
            $k = strtolower(trim((string) $key));
            $result[] = $labels[$k] ?? $legacy[$k] ?? ucfirst(str_replace('_', ' ', $k));
        }

        return $result;
    }

    /**
     * @return list<array{id: int, key: string, label: string, sort_order: int, is_active: bool}>
     */
    private static function legacyAsItems(): array
    {
        $items = [];
        $sort = 0;
        foreach (ServiceAreaPricing::LEGACY_INCLUDE_KEYS as $key) {
            $items[] = [
                'id' => 0,
                'key' => $key,
                'label' => ServiceAreaPricing::LEGACY_INCLUDE_LABELS[$key],
                'sort_order' => $sort++,
                'is_active' => true,
            ];
        }

        return $items;
    }
}