<?php

namespace App\Services\Vendor;

use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Vendor;
use App\Models\VendorProduct;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminVendorProductListService
{
    /**
     * @return array<string, int>
     */
    public function stats(Vendor $vendor): array
    {
        $base = VendorProduct::query()->where('vendor_id', $vendor->id);

        // Align with stockQuantity(): inventory 0 + products.stock > 0 is still in stock.
        $outOfStock = (clone $base)
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->whereHas('inventory', fn ($inv) => $inv->where('quantity', '<=', 0))
                        ->orWhereDoesntHave('inventory');
                })->whereHas('product', fn ($p) => $p->where('stock', '<=', 0));
            })
            ->count();

        return [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->marketplaceLive()->count(),
            'disabled' => (clone $base)->where('disabled_by_admin', true)->count(),
            'draft' => (clone $base)->whereHas('product', fn ($q) => $q->where('status', 'draft'))->count(),
            'out_of_stock' => $outOfStock,
        ];
    }

    public function paginate(Vendor $vendor, Request $request): LengthAwarePaginator
    {
        $query = VendorProduct::query()
            ->with([
                'product.category',
                'product.services',
                'product.primaryImage',
                'product.images',
                'product.firstImage',
                'product.variants',
                'inventory',
                'currentPrice',
                'disabledByAdminUser',
            ])
            ->where('vendor_id', $vendor->id);

        if ($request->filled('status')) {
            $status = $request->query('status');
            if ($status === 'disabled_by_admin') {
                $query->where('disabled_by_admin', true);
            } elseif ($status === 'out_of_stock') {
                // Match stockQuantity(): inventory 0 with products.stock > 0 is NOT out of stock.
                $query->where(function ($q) {
                    $q->whereHas('inventory', fn ($inv) => $inv->where('quantity', '<=', 0))
                        ->orWhereDoesntHave('inventory');
                })->whereHas('product', fn ($p) => $p->where('stock', '<=', 0));
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('category_id')) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', $request->integer('category_id')));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->query('date_to'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        $sort = $request->query('sort', 'newest');
        match ($sort) {
            'oldest' => $query->oldest('vendor_products.created_at'),
            'name' => $query->orderBy(
                Product::select('name')->whereColumn('products.id', 'vendor_products.product_id')
            ),
            'price_high' => $query->orderByDesc(
                Product::select('price')->whereColumn('products.id', 'vendor_products.product_id')
            ),
            'price_low' => $query->orderBy(
                Product::select('price')->whereColumn('products.id', 'vendor_products.product_id')
            ),
            'stock_low' => $query->orderByRaw(
                'COALESCE('
                .'(SELECT quantity FROM vendor_inventory WHERE vendor_product_id = vendor_products.id LIMIT 1), '
                .'(SELECT stock FROM products WHERE id = vendor_products.product_id LIMIT 1), '
                .'0) ASC'
            ),
            default => $query->latest('vendor_products.created_at'),
        };

        return $query->paginate($request->integer('per_page', 20))->withQueryString();
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    public function salesCounts(int $vendorId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return OrderItem::query()
            ->select('product_id', DB::raw('SUM(quantity) as total_sales'))
            ->whereIn('product_id', $productIds)
            ->whereHas('order.vendorMappings', fn ($q) => $q->where('vendor_id', $vendorId))
            ->groupBy('product_id')
            ->pluck('total_sales', 'product_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Category>
     */
    public function categoriesForVendor(Vendor $vendor)
    {
        $categoryIds = VendorProduct::query()
            ->where('vendor_products.vendor_id', $vendor->id)
            ->join('products', 'products.id', '=', 'vendor_products.product_id')
            ->whereNotNull('products.category_id')
            ->distinct()
            ->pluck('products.category_id');

        return Category::query()->whereIn('id', $categoryIds)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Admin/API list row — matches web vendor products table fields.
     *
     * @return array<string, mixed>
     */
    public function formatListItem(VendorProduct $vp, int $sales = 0): array
    {
        $vp->loadMissing([
            'product.category',
            'product.services',
            'product.primaryImage',
            'product.images',
            'product.firstImage',
            'product.variants',
            'inventory',
            'currentPrice',
        ]);
        $product = $vp->product;
        $price = (float) ($vp->currentPrice?->price ?? $product?->price ?? 0);
        $stock = $vp->stockQuantity();

        return [
            'id' => $vp->id,
            'vendor_product_id' => $vp->id,
            'product_id' => $vp->product_id,
            'name' => $product?->name,
            'sku' => $product?->sku,
            'category' => $product?->category?->name,
            'price' => round($price, 2),
            'price_formatted' => 'AED '.number_format($price, 2),
            'stock' => $stock,
            'stock_quantity' => $stock,
            'sales' => $sales,
            'status' => $vp->status,
            'product_status' => $product?->status,
            'disabled_by_admin' => (bool) $vp->disabled_by_admin,
            'is_enabled' => $vp->isAdminLive(),
            'is_live' => $vp->isAdminLive(),
            'is_low_stock' => $vp->isLowStock(),
            'is_out_of_stock' => $vp->isOutOfStock(),
            'image_url' => $this->resolveProductImageUrl($product),
            'created_at' => $vp->created_at?->toIso8601String(),
            'updated_at' => $vp->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Same mapping as management cards: product images, then category/service fallbacks.
     */
    private function resolveProductImageUrl(?Product $product): ?string
    {
        if ($product === null) {
            return null;
        }

        $product->loadMissing(['primaryImage', 'images', 'firstImage', 'category', 'services']);

        $candidates = [];
        $primary = $product->relationLoaded('primaryImage') ? $product->getRelation('primaryImage') : null;
        if ($primary?->image_path) {
            $candidates[] = (string) $primary->image_path;
        }

        if ($product->relationLoaded('images')) {
            foreach (\App\Models\ProductImage::uniqueByPath($product->images) as $img) {
                if ($img->image_path) {
                    $candidates[] = (string) $img->image_path;
                }
            }
        }

        $first = $product->relationLoaded('firstImage') ? $product->getRelation('firstImage') : null;
        if ($first?->image_path) {
            $candidates[] = (string) $first->image_path;
        }

        if ($product->image) {
            $candidates[] = (string) $product->image;
        }

        $categoryImage = $product->category?->image;
        if (is_string($categoryImage) && $categoryImage !== '') {
            $candidates[] = $categoryImage;
        }

        if ($product->relationLoaded('services')) {
            foreach ($product->services as $service) {
                $serviceImage = $service->image ?? null;
                if (is_string($serviceImage) && $serviceImage !== '') {
                    $candidates[] = $serviceImage;
                }
            }
        }

        foreach (array_values(array_unique($candidates)) as $path) {
            $url = \App\Models\ProductImage::buildFullUrl($path);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return $product->listCardImageUrl();
    }
}
