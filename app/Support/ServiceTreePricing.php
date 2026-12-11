<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Optional tree / palm-tree quantity pricing for service products only.
 *
 * Admin configures unit prices + visibility on Product Settings (global service pricing).
 * Customer may skip quantities and keep the normal/base service price, or enter counts
 * so checkout adds (trees × price_per_tree) + (palms × price_per_palm_tree).
 */
final class ServiceTreePricing
{
    public const SETTING_SHOW = 'service_show_tree_options';

    public const SETTING_PRICE_PER_TREE = 'service_price_per_tree';

    public const SETTING_PRICE_PER_PALM = 'service_price_per_palm_tree';

    private static ?bool $cartsTableReady = null;

    private static ?bool $orderItemsTableReady = null;

    /** Clear schema cache (tests / after migrate). */
    public static function clearSchemaCache(): void
    {
        self::$cartsTableReady = null;
        self::$orderItemsTableReady = null;
    }

    /**
     * True when carts.tree_quantity / palm_tree_quantity exist (migration applied).
     * Prevents cart/add 500 on servers that pulled code before migrate.
     */
    public static function cartsTableReady(): bool
    {
        if (self::$cartsTableReady === null) {
            try {
                self::$cartsTableReady = Schema::hasTable('carts')
                    && Schema::hasColumn('carts', 'tree_quantity')
                    && Schema::hasColumn('carts', 'palm_tree_quantity');
            } catch (\Throwable) {
                self::$cartsTableReady = false;
            }
        }

        return self::$cartsTableReady;
    }

    /**
     * True when order_items tree/palm columns exist.
     */
    public static function orderItemsTableReady(): bool
    {
        if (self::$orderItemsTableReady === null) {
            try {
                self::$orderItemsTableReady = Schema::hasTable('order_items')
                    && Schema::hasColumn('order_items', 'tree_quantity')
                    && Schema::hasColumn('order_items', 'palm_tree_quantity');
            } catch (\Throwable) {
                self::$orderItemsTableReady = false;
            }
        }

        return self::$orderItemsTableReady;
    }

    /**
     * @return array{
     *     show_tree_options: bool,
     *     price_per_tree: float,
     *     price_per_palm_tree: float
     * }
     */
    public static function globalConfig(): array
    {
        $showRaw = Setting::get(self::SETTING_SHOW, '0');
        $treeRaw = Setting::get(self::SETTING_PRICE_PER_TREE, '0');
        $palmRaw = Setting::get(self::SETTING_PRICE_PER_PALM, '0');

        return [
            'show_tree_options' => filter_var($showRaw, FILTER_VALIDATE_BOOLEAN),
            'price_per_tree' => max(0, round((float) ($treeRaw === null || $treeRaw === '' ? 0 : $treeRaw), 2)),
            'price_per_palm_tree' => max(0, round((float) ($palmRaw === null || $palmRaw === '' ? 0 : $palmRaw), 2)),
        ];
    }

    public static function saveGlobal(bool $show, float $pricePerTree, float $pricePerPalmTree): void
    {
        Setting::set(self::SETTING_SHOW, $show ? '1' : '0', 'boolean', 'services');
        Setting::set(self::SETTING_PRICE_PER_TREE, (string) max(0, round($pricePerTree, 2)), 'text', 'services');
        Setting::set(self::SETTING_PRICE_PER_PALM, (string) max(0, round($pricePerPalmTree, 2)), 'text', 'services');
    }

    public static function vendorSettingKey(int $vendorId, string $suffix): string
    {
        return 'vendor_'.$vendorId.'_'.$suffix;
    }

    /**
     * @return array{show_tree_options: bool, price_per_tree: float, price_per_palm_tree: float}
     */
    public static function vendorConfig(int $vendorId): array
    {
        $showRaw = Setting::get(self::vendorSettingKey($vendorId, 'service_show_tree_options'), '0');
        $treeRaw = Setting::get(self::vendorSettingKey($vendorId, 'service_price_per_tree'), '0');
        $palmRaw = Setting::get(self::vendorSettingKey($vendorId, 'service_price_per_palm_tree'), '0');

        return [
            'show_tree_options' => filter_var($showRaw, FILTER_VALIDATE_BOOLEAN),
            'price_per_tree' => max(0, round((float) ($treeRaw === null || $treeRaw === '' ? 0 : $treeRaw), 2)),
            'price_per_palm_tree' => max(0, round((float) ($palmRaw === null || $palmRaw === '' ? 0 : $palmRaw), 2)),
        ];
    }

    /**
     * @return array{show_tree_options: bool, price_per_tree: float, price_per_palm_tree: float}
     */
    public static function resolveConfigForProduct(Product $product): array
    {
        $vendorId = (int) ($product->vendor_id ?? 0);
        if ($vendorId > 0) {
            return self::vendorConfig($vendorId);
        }

        return self::globalConfig();
    }

    public static function saveVendor(int $vendorId, bool $show, float $pricePerTree, float $pricePerPalmTree): void
    {
        Setting::set(self::vendorSettingKey($vendorId, 'service_show_tree_options'), $show ? '1' : '0', 'boolean', 'vendor_services');
        Setting::set(self::vendorSettingKey($vendorId, 'service_price_per_tree'), (string) max(0, round($pricePerTree, 2)), 'text', 'vendor_services');
        Setting::set(self::vendorSettingKey($vendorId, 'service_price_per_palm_tree'), (string) max(0, round($pricePerPalmTree, 2)), 'text', 'vendor_services');
    }

    /**
     * @return array<string, mixed>
     */
    public static function vendorUiPayload(int $vendorId): array
    {
        $config = self::vendorConfig($vendorId);
        $show = $config['show_tree_options'];
        $tree = $config['price_per_tree'];
        $palm = $config['price_per_palm_tree'];
        $includes = ServiceAreaPricing::vendorConfig($vendorId)['price_includes'];

        $includeOptions = [];
        foreach (ServiceAreaPricing::INCLUDE_KEYS as $key) {
            $includeOptions[] = [
                'key' => $key,
                'label' => ServiceAreaPricing::INCLUDE_LABELS[$key],
                'selected' => (bool) ($includes[$key] ?? false),
            ];
        }

        return [
            'vendor_id' => $vendorId,
            'show_on_client_products_services' => $show,
            'toggle_label' => ServiceAreaPricing::CLIENT_VISIBILITY_TOGGLE_LABEL,
            'toggle_description' => ServiceAreaPricing::CLIENT_VISIBILITY_TOGGLE_DESCRIPTION,
            'price_per_tree' => $tree,
            'price_per_tree_label' => 'Price per tree',
            'price_per_tree_description' => 'Unit price for each tree. Customers choose quantity (number of trees) on the service product.',
            'price_per_tree_suffix' => 'AED / tree',
            'price_per_palm_tree' => $palm,
            'price_per_palm_tree_label' => 'Price per palm tree',
            'price_per_palm_tree_description' => 'Unit price for each palm. Customers choose quantity (number of palms) on the service product.',
            'price_per_palm_tree_suffix' => 'AED / palm',
            'currency' => 'AED',
            'price_includes' => $includes,
            'price_includes_options' => $includeOptions,
            'price_includes_labels' => ServiceAreaPricing::includeLabels($includes),
            'applies_to' => 'vendor_catalog_products',
            'optional_for_customer' => true,
            'note' => 'Customer may skip tree/palm quantity and continue with the normal/base service price.',
        ];
    }

    /**
     * Tree / palm admin toggle (separate from area-pricing show_on_client in vendor settings).
     */
    public static function treePalmVisibleOnClientForProduct(Product $product): bool
    {
        if (! ServiceAreaPricing::appliesToProduct($product)) {
            return false;
        }

        return (bool) self::resolveConfigForProduct($product)['show_tree_options'];
    }

    /**
     * Whether the customer UI should offer tree/palm quantity inputs for this product.
     */
    public static function isEnabledForProduct(Product $product): bool
    {
        if (! ServiceAreaPricing::appliesToProduct($product)) {
            return false;
        }

        $config = self::resolveConfigForProduct($product);
        if (! $config['show_tree_options']) {
            return false;
        }

        return $config['price_per_tree'] > 0 || $config['price_per_palm_tree'] > 0;
    }

    /**
     * Admin UI payload — ONLY fields from the Product Settings screenshot.
     * No fixed / per_m2 / catalog price mix.
     *
     * @return array<string, mixed>
     */
    public static function adminUiPayload(): array
    {
        $config = self::globalConfig();
        $show = $config['show_tree_options'];
        $tree = $config['price_per_tree'];
        $palm = $config['price_per_palm_tree'];
        $includes = ServiceAreaPricing::globalConfig()['price_includes'];

        $includeOptions = [];
        foreach (ServiceAreaPricing::INCLUDE_KEYS as $key) {
            $includeOptions[] = [
                'key' => $key,
                'label' => ServiceAreaPricing::INCLUDE_LABELS[$key],
                'selected' => (bool) ($includes[$key] ?? false),
            ];
        }

        return [
            'show_on_client_products_services' => $show,
            // Legacy / Postman alias — same toggle (save accepts either key).
            'show_tree_options' => $show,
            'toggle_label' => ServiceAreaPricing::CLIENT_VISIBILITY_TOGGLE_LABEL,
            'toggle_description' => ServiceAreaPricing::CLIENT_VISIBILITY_TOGGLE_DESCRIPTION,
            'price_per_tree' => $tree,
            'price_per_tree_label' => 'Price per tree',
            'price_per_tree_description' => 'Unit price for each tree. Customers choose quantity (number of trees) on the service product.',
            'price_per_tree_suffix' => 'AED / tree',
            'price_per_palm_tree' => $palm,
            'price_per_palm_tree_label' => 'Price per palm tree',
            'price_per_palm_tree_description' => 'Unit price for each palm. Customers choose quantity (number of palms) on the service product.',
            'price_per_palm_tree_suffix' => 'AED / palm',
            'currency' => 'AED',
            'price_includes' => $includes,
            'price_includes_options' => $includeOptions,
            'price_includes_labels' => ServiceAreaPricing::includeLabels($includes),
            'applies_to' => 'admin_owned_products_and_services',
            'optional_for_customer' => true,
            'note' => 'These prices apply to ALL admin-owned products and services (same rate for every listing). Per m² / fixed stay per product via catalog area-pricing APIs.',
        ];
    }

    /**
     * Customer product detail fields — only for services when admin enabled + priced rows.
     *
     * @return array<string, mixed>
     */
    /**
     * Shop GET /api/shop/products/{id} — dedicated block for the Trees & palm trees UI section.
     *
     * @return array<string, mixed>
     */
    public static function shopProductTreeSection(Product $product): array
    {
        $fields = self::productApiFields($product);
        $vendorOwned = (int) ($product->vendor_id ?? 0) > 0;
        $visible = self::treePalmVisibleOnClientForProduct($product)
            && (bool) ($fields['show_tree_options'] ?? false);

        return array_merge([
            'section_title' => 'Trees & palm trees',
            'section_description' => $vendorOwned
                ? 'Optional. Add tree and palm counts below. Each line uses its rate from vendor pricing.'
                : 'Optional. Add tree and palm counts below. Each line uses admin tree/palm pricing.',
            'visible' => $visible,
        ], $fields);
    }

    public static function productApiFields(Product $product): array
    {
        if (! ServiceAreaPricing::appliesToProduct($product)) {
            return [
                'show_tree_palm_on_client' => false,
                'show_tree_options' => false,
                'tree_pricing' => null,
            ];
        }

        $config = self::resolveConfigForProduct($product);
        $show = $config['show_tree_options'];
        $tree = $config['price_per_tree'];
        $palm = $config['price_per_palm_tree'];
        $treeRow = $show && $tree > 0;
        $palmRow = $show && $palm > 0;
        $enabled = $show && ($treeRow || $palmRow);

        return [
            'show_tree_palm_on_client' => $show,
            'show_tree_options' => $enabled,
            'tree_pricing' => [
                'enabled' => $enabled,
                'optional' => true,
                'requires_quantity' => false,
                'note' => 'Optional. Skip to keep the normal/base service price. Enter quantity to add unit pricing.',
                'trees' => $treeRow ? [
                    'key' => 'tree_quantity',
                    'aliases' => ['trees', 'tree_count', 'number_of_trees'],
                    'label' => 'Number of trees',
                    'unit' => 'tree',
                    'unit_price' => $tree,
                    'unit_price_label' => ServiceAreaPricing::formatMoney($tree).' / tree',
                    'optional' => true,
                ] : null,
                'palm_trees' => $palmRow ? [
                    'key' => 'palm_tree_quantity',
                    'aliases' => ['palms', 'palm_trees', 'palm_count', 'number_of_palm_trees'],
                    'label' => 'Number of palm trees',
                    'unit' => 'palm',
                    'unit_price' => $palm,
                    'unit_price_label' => ServiceAreaPricing::formatMoney($palm).' / palm',
                    'optional' => true,
                ] : null,
            ],
        ];
    }

    /** Zero or negative numeric placeholders mean "not selected" (common in mobile forms). */
    public static function isOmittableQuantityPlaceholder(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return true;
            }
        }

        return is_numeric($value) && (float) $value <= 0;
    }

    public static function normalizeQuantity(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        if (! is_numeric($value)) {
            return null;
        }

        $qty = (int) round((float) $value);

        return $qty > 0 ? $qty : null;
    }

    /**
     * Resolve optional tree quantity from request aliases.
     */
    public static function resolveTreeQuantityFromRequest(Request $request): mixed
    {
        foreach ([
            'tree_quantity',
            'treeQuantity',
            'trees',
            'tree_count',
            'treeCount',
            'number_of_trees',
            'numberOfTrees',
        ] as $key) {
            if ($request->exists($key) && $request->input($key) !== null && $request->input($key) !== '') {
                return $request->input($key);
            }
        }

        foreach (['pricing', 'tree_pricing', 'service_pricing', 'data'] as $nestKey) {
            $nested = $request->input($nestKey);
            if (! is_array($nested)) {
                continue;
            }
            foreach (['tree_quantity', 'trees', 'tree_count', 'number_of_trees'] as $key) {
                if (array_key_exists($key, $nested) && $nested[$key] !== null && $nested[$key] !== '') {
                    return $nested[$key];
                }
            }
        }

        return null;
    }

    /**
     * Resolve optional palm quantity from request aliases.
     */
    public static function resolvePalmQuantityFromRequest(Request $request): mixed
    {
        foreach ([
            'palm_tree_quantity',
            'palmTreeQuantity',
            'palm_trees',
            'palmTrees',
            'palms',
            'palm_count',
            'palmCount',
            'number_of_palm_trees',
            'numberOfPalmTrees',
        ] as $key) {
            if ($request->exists($key) && $request->input($key) !== null && $request->input($key) !== '') {
                return $request->input($key);
            }
        }

        foreach (['pricing', 'tree_pricing', 'service_pricing', 'data'] as $nestKey) {
            $nested = $request->input($nestKey);
            if (! is_array($nested)) {
                continue;
            }
            foreach (['palm_tree_quantity', 'palm_trees', 'palms', 'palm_count', 'number_of_palm_trees'] as $key) {
                if (array_key_exists($key, $nested) && $nested[$key] !== null && $nested[$key] !== '') {
                    return $nested[$key];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function resolveTreeQuantityFromArray(array $row): mixed
    {
        foreach (['tree_quantity', 'treeQuantity', 'trees', 'tree_count', 'number_of_trees'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function resolvePalmQuantityFromArray(array $row): mixed
    {
        foreach (['palm_tree_quantity', 'palmTreeQuantity', 'palm_trees', 'palms', 'palm_count', 'number_of_palm_trees'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    /**
     * Buy Now / order-summary preview often omits tree/palm or sends 0 placeholders.
     * Reuse the latest persisted cart line per field when the request has no positive qty.
     *
     * @return array{0: ?int, 1: ?int}
     */
    public static function resolvedQuantitiesForBuyNow(
        int $userId,
        int $productId,
        mixed $treeRaw,
        mixed $palmRaw
    ): array {
        $tree = self::normalizeQuantity($treeRaw);
        $palm = self::normalizeQuantity($palmRaw);

        if (($tree !== null && $palm !== null) || ! self::cartsTableReady()) {
            return [$tree, $palm];
        }

        $cartRow = \App\Models\Cart::query()
            ->where('user_id', $userId)
            ->where('product_id', $productId)
            ->orderByDesc('id')
            ->first(['tree_quantity', 'palm_tree_quantity']);

        if ($cartRow === null) {
            return [$tree, $palm];
        }

        if ($tree === null && $cartRow->tree_quantity !== null && (int) $cartRow->tree_quantity > 0) {
            $tree = (int) $cartRow->tree_quantity;
        }
        if ($palm === null && $cartRow->palm_tree_quantity !== null && (int) $cartRow->palm_tree_quantity > 0) {
            $palm = (int) $cartRow->palm_tree_quantity;
        }

        return [$tree, $palm];
    }

    /**
     * Validate optional quantities. Returns error message or null.
     */
    public static function validateQuantitiesMessage(Product $product, mixed $treeRaw, mixed $palmRaw): ?string
    {
        if (! ServiceAreaPricing::appliesToProduct($product)) {
            if (($treeRaw !== null && $treeRaw !== '') || ($palmRaw !== null && $palmRaw !== '')) {
                return 'Tree / palm quantities apply only to service products.';
            }

            return null;
        }

        if ($treeRaw !== null && $treeRaw !== '' && self::normalizeQuantity($treeRaw) === null && ! self::isOmittableQuantityPlaceholder($treeRaw)) {
            return 'Number of trees must be a positive whole number when provided (e.g. 1, 2, 5). Send as tree_quantity (or trees).';
        }

        if ($palmRaw !== null && $palmRaw !== '' && self::normalizeQuantity($palmRaw) === null && ! self::isOmittableQuantityPlaceholder($palmRaw)) {
            return 'Number of palm trees must be a positive whole number when provided (e.g. 1, 2, 5). Send as palm_tree_quantity (or palms).';
        }

        return null;
    }

    /**
     * Normalize customer quantities for a service line.
     * When the feature is off or a unit price is 0, that quantity is ignored (not required).
     *
     * @return array{tree_quantity: ?int, palm_tree_quantity: ?int, price_per_tree: float, price_per_palm_tree: float}
     */
    public static function resolveForCheckout(Product $product, mixed $treeRaw, mixed $palmRaw): array
    {
        $config = self::resolveConfigForProduct($product);
        $empty = [
            'tree_quantity' => null,
            'palm_tree_quantity' => null,
            'price_per_tree' => 0.0,
            'price_per_palm_tree' => 0.0,
        ];

        if (! ServiceAreaPricing::appliesToProduct($product) || ! $config['show_tree_options']) {
            return $empty;
        }

        $treeQty = self::normalizeQuantity($treeRaw);
        $palmQty = self::normalizeQuantity($palmRaw);
        $treeRate = $config['price_per_tree'];
        $palmRate = $config['price_per_palm_tree'];

        if ($treeRate <= 0) {
            $treeQty = null;
        }
        if ($palmRate <= 0) {
            $palmQty = null;
        }

        return [
            'tree_quantity' => $treeQty,
            'palm_tree_quantity' => $palmQty,
            'price_per_tree' => $treeRate,
            'price_per_palm_tree' => $palmRate,
        ];
    }

    /**
     * Extra amount added on top of the normal/base service line total.
     */
    public static function addonTotal(?int $treeQuantity, ?int $palmTreeQuantity, ?float $pricePerTree = null, ?float $pricePerPalm = null): float
    {
        $config = self::globalConfig();
        $treeRate = $pricePerTree !== null ? max(0, round($pricePerTree, 2)) : $config['price_per_tree'];
        $palmRate = $pricePerPalm !== null ? max(0, round($pricePerPalm, 2)) : $config['price_per_palm_tree'];

        $total = 0.0;
        if ($treeQuantity !== null && $treeQuantity > 0 && $treeRate > 0) {
            $total += $treeQuantity * $treeRate;
        }
        if ($palmTreeQuantity !== null && $palmTreeQuantity > 0 && $palmRate > 0) {
            $total += $palmTreeQuantity * $palmRate;
        }

        return round($total, 2);
    }

    /**
     * Cart / order line API fields for tree/palm quantities.
     *
     * @return array<string, mixed>
     */
    public static function lineApiFields(
        Product $product,
        ?int $treeQuantity,
        ?int $palmTreeQuantity,
        ?float $pricePerTree = null,
        ?float $pricePerPalm = null
    ): array {
        $config = self::resolveConfigForProduct($product);
        $treeRate = $pricePerTree !== null ? max(0, round($pricePerTree, 2)) : $config['price_per_tree'];
        $palmRate = $pricePerPalm !== null ? max(0, round($pricePerPalm, 2)) : $config['price_per_palm_tree'];
        $addon = self::addonTotal($treeQuantity, $palmTreeQuantity, $treeRate, $palmRate);
        $enabled = self::isEnabledForProduct($product);

        $breakdown = null;
        if ($addon > 0) {
            $parts = [];
            if ($treeQuantity !== null && $treeQuantity > 0 && $treeRate > 0) {
                $parts[] = $treeQuantity.' × '.$treeRate;
            }
            if ($palmTreeQuantity !== null && $palmTreeQuantity > 0 && $palmRate > 0) {
                $parts[] = $palmTreeQuantity.' × '.$palmRate;
            }
            $breakdown = [
                'tree_quantity' => $treeQuantity,
                'palm_tree_quantity' => $palmTreeQuantity,
                'price_per_tree' => $treeRate > 0 ? $treeRate : null,
                'price_per_palm_tree' => $palmRate > 0 ? $palmRate : null,
                'addon_total' => $addon,
                'addon_total_label' => ServiceAreaPricing::formatMoney($addon),
                'formula' => implode(' + ', $parts).' = '.$addon,
            ];
        }

        return [
            'show_tree_options' => $enabled,
            'tree_quantity' => $enabled ? $treeQuantity : null,
            'palm_tree_quantity' => $enabled ? $palmTreeQuantity : null,
            'price_per_tree' => $enabled && $treeRate > 0 ? $treeRate : null,
            'price_per_palm_tree' => $enabled && $palmRate > 0 ? $palmRate : null,
            'tree_palm_addon' => $addon,
            'tree_palm_addon_label' => ServiceAreaPricing::formatMoney($addon),
            'tree_pricing_breakdown' => $breakdown,
        ];
    }

    /**
     * Checkout / order UI: split optional Trees / Palm Trees into separate line items.
     *
     * - Qty 0 / null → only the base service line (base price only).
     * - Qty > 0 → base line (base price) + one row per selected add-on.
     *   Example name: "Palm Trees (2 × AED 50)" with line_total 100.
     * Does not change cart/order persistence (still one DB row); display/payload only.
     *
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    public static function expandCheckoutDisplayLines(array $line): array
    {
        $treeQty = isset($line['tree_quantity']) ? (int) $line['tree_quantity'] : 0;
        $palmQty = isset($line['palm_tree_quantity']) ? (int) $line['palm_tree_quantity'] : 0;
        $treeRate = isset($line['price_per_tree']) ? (float) $line['price_per_tree'] : 0.0;
        $palmRate = isset($line['price_per_palm_tree']) ? (float) $line['price_per_palm_tree'] : 0.0;

        $addon = isset($line['tree_palm_addon'])
            ? round((float) $line['tree_palm_addon'], 2)
            : self::addonTotal(
                $treeQty > 0 ? $treeQty : null,
                $palmQty > 0 ? $palmQty : null,
                $treeRate > 0 ? $treeRate : null,
                $palmRate > 0 ? $palmRate : null
            );

        $fullTotal = isset($line['line_total']) ? round((float) $line['line_total'], 2) : 0.0;
        $baseTotal = isset($line['base_line_total'])
            ? round((float) $line['base_line_total'], 2)
            : round(max(0, $fullTotal - $addon), 2);

        $base = $line;
        $base['line_kind'] = 'service';
        $base['is_addon'] = false;
        $base['line_total'] = $baseTotal;
        $base['line_total_label'] = ServiceAreaPricing::formatMoney($baseTotal);
        $base['base_line_total'] = $baseTotal;
        $base['base_line_total_label'] = ServiceAreaPricing::formatMoney($baseTotal);
        // Keep qty/rate metadata on the base row for editors; money is base-only.
        $base['tree_palm_addon'] = $addon;
        $base['tree_palm_addon_label'] = ServiceAreaPricing::formatMoney($addon);

        if ($addon <= 0) {
            return [$base];
        }

        $parentProductId = isset($line['product_id']) ? (int) $line['product_id'] : null;
        $lines = [$base];

        if ($treeQty > 0 && $treeRate > 0) {
            $lines[] = self::addonDisplayLine(
                kind: 'tree_addon',
                label: 'Trees',
                quantity: $treeQty,
                unitPrice: $treeRate,
                parentProductId: $parentProductId,
                currency: isset($line['currency']) ? (string) $line['currency'] : null,
            );
        }

        if ($palmQty > 0 && $palmRate > 0) {
            $lines[] = self::addonDisplayLine(
                kind: 'palm_addon',
                label: 'Palm Trees',
                quantity: $palmQty,
                unitPrice: $palmRate,
                parentProductId: $parentProductId,
                currency: isset($line['currency']) ? (string) $line['currency'] : null,
            );
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private static function addonDisplayLine(
        string $kind,
        string $label,
        int $quantity,
        float $unitPrice,
        ?int $parentProductId,
        ?string $currency = null,
    ): array {
        $unitPrice = round(max(0, $unitPrice), 2);
        $lineTotal = round($quantity * $unitPrice, 2);
        $unitLabel = ServiceAreaPricing::formatMoney($unitPrice);
        $name = $label.' ('.$quantity.' × '.$unitLabel.')';

        $row = [
            'line_kind' => $kind,
            'is_addon' => true,
            'product_id' => $parentProductId,
            'parent_product_id' => $parentProductId,
            'name' => $name,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'unit_price_label' => $unitLabel,
            'line_total' => $lineTotal,
            'line_total_label' => ServiceAreaPricing::formatMoney($lineTotal),
            'base_line_total' => $lineTotal,
            'base_line_total_label' => ServiceAreaPricing::formatMoney($lineTotal),
            'tree_quantity' => $kind === 'tree_addon' ? $quantity : null,
            'palm_tree_quantity' => $kind === 'palm_addon' ? $quantity : null,
            'price_per_tree' => $kind === 'tree_addon' ? $unitPrice : null,
            'price_per_palm_tree' => $kind === 'palm_addon' ? $unitPrice : null,
            'tree_palm_addon' => $lineTotal,
            'tree_palm_addon_label' => ServiceAreaPricing::formatMoney($lineTotal),
            'required_area' => null,
            'booking_date' => null,
            'booking_slot' => null,
            'selected_option_ids' => [],
        ];

        if ($currency !== null && $currency !== '') {
            $row['currency'] = $currency;
        }

        return $row;
    }

    /**
     * Client visibility toggle for tree/palm settings APIs (single field — same as area pricing).
     */
    public static function resolveShowOnClientFromRequest(Request $request): ?bool
    {
        return self::resolveShowOnClientFromArray($request->all());
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function resolveShowOnClientFromArray(array $input): ?bool
    {
        foreach ([
            'show_on_client_products_services',
            'show_tree_options',
            'showTreeOptions',
            'show_on_customer_service_products',
            'show_on_client',
            'showOnClientProductsServices',
        ] as $key) {
            if (! array_key_exists($key, $input) || $input[$key] === null || $input[$key] === '') {
                continue;
            }
            $parsed = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            return $parsed ?? (bool) $input[$key];
        }

        return null;
    }

    /**
     * Normalize admin form-data for tree pricing fields onto the request.
     */
    public static function normalizeAdminFormData(Request $request): void
    {
        $all = $request->all();

        $show = self::resolveShowOnClientFromArray($all);

        foreach (['price_per_tree', 'pricePerTree'] as $key) {
            if (isset($all[$key]) && $all[$key] !== null && $all[$key] !== '') {
                $all['price_per_tree'] = $all[$key];
                break;
            }
        }

        foreach (['price_per_palm_tree', 'pricePerPalmTree', 'price_per_palm'] as $key) {
            if (isset($all[$key]) && $all[$key] !== null && $all[$key] !== '') {
                $all['price_per_palm_tree'] = $all[$key];
                break;
            }
        }

        $nested = $all['tree_pricing'] ?? null;
        if (is_string($nested)) {
            $decoded = json_decode($nested, true);
            $nested = is_array($decoded) ? $decoded : null;
        }
        if (is_array($nested)) {
            if ($show === null) {
                foreach (['show', 'show_tree_options', 'show_on_client_products_services'] as $nestedShowKey) {
                    if (array_key_exists($nestedShowKey, $nested)) {
                        $show = filter_var(
                            $nested[$nestedShowKey],
                            FILTER_VALIDATE_BOOLEAN,
                            FILTER_NULL_ON_FAILURE
                        ) ?? (bool) $nested[$nestedShowKey];
                        break;
                    }
                }
            }
            if (! isset($all['price_per_tree']) && array_key_exists('price_per_tree', $nested)) {
                $all['price_per_tree'] = $nested['price_per_tree'];
            }
            if (! isset($all['price_per_palm_tree']) && array_key_exists('price_per_palm_tree', $nested)) {
                $all['price_per_palm_tree'] = $nested['price_per_palm_tree'];
            }
        }

        if ($show === null) {
            $show = (bool) self::globalConfig()['show_tree_options'];
        }

        $all['show_on_client_products_services'] = filter_var(
            $show,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) ?? (bool) $show;

        $request->replace($all);
    }

    /**
     * @return array{show_tree_options: bool, price_per_tree: float, price_per_palm_tree: float}|null
     */
    public static function validatedFromRequest(Request $request): ?array
    {
        $hasAny = $request->has('show_on_client_products_services')
            || $request->has('price_per_tree')
            || $request->has('price_per_palm_tree')
            || $request->has('tree_pricing');

        if (! $hasAny) {
            return null;
        }

        $current = self::globalConfig();

        return [
            'show_tree_options' => $request->has('show_on_client_products_services')
                ? (bool) $request->boolean('show_on_client_products_services')
                : $current['show_tree_options'],
            'price_per_tree' => $request->has('price_per_tree')
                ? max(0, round((float) $request->input('price_per_tree'), 2))
                : $current['price_per_tree'],
            'price_per_palm_tree' => $request->has('price_per_palm_tree')
                ? max(0, round((float) $request->input('price_per_palm_tree'), 2))
                : $current['price_per_palm_tree'],
        ];
    }
}
