<?php

namespace App\Services\Vendor;

use App\Enums\VendorStatus;
use App\Models\Vendor;
use App\Models\VendorProduct;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

class AdminVendorMobileService
{
    public function __construct(
        private readonly AdminMarketplaceAnalyticsService $analytics,
        private readonly AdminVendorMetricsService $metrics,
        private readonly AdminVendorProductListService $productList,
        private readonly VendorProductService $vendorProducts
    ) {}

    /**
     * Admin mobile — Vendor Management screen (summary cards + vendor list).
     *
     * @return array<string, mixed>
     */
    public function managementIndex(Request $request): array
    {
        $overview = $this->analytics->overview();
        $managedVendorCount = Vendor::query()
            ->whereIn('status', [
                VendorStatus::Approved->value,
                VendorStatus::Suspended->value,
            ])
            ->count();

        $paginator = $this->vendorQuery($request)->paginate(
            min($request->integer('per_page', 15), 100)
        );

        $vendorIds = collect($paginator->items())->pluck('id')->all();
        $metricsMap = $this->metrics->mapForVendorIds($vendorIds);

        return [
            'summary' => [
                'vendors' => $managedVendorCount,
                'products' => (int) ($overview['products']['total'] ?? 0),
                'revenue' => (float) ($overview['revenue']['gross'] ?? 0),
                'revenue_formatted' => $this->formatAed((float) ($overview['revenue']['gross'] ?? 0)),
            ],
            'items' => collect($paginator->items())
                ->map(fn (Vendor $vendor) => $this->formatManagementListItem(
                    $vendor,
                    $metricsMap[$vendor->id] ?? null
                ))
                ->values()
                ->all(),
            'pagination' => $this->pagination($paginator),
        ];
    }

    /**
     * Admin — pick vendor, then per-service area pricing (08c admin mirror).
     *
     * @return array<string, mixed>
     */
    public function areaPricingVendorList(Request $request): array
    {
        $paginator = $this->vendorQuery($request)->paginate(
            min($request->integer('per_page', 15), 100)
        );

        return [
            'screen_title' => 'Vendor service pricing',
            'screen_subtitle' => 'Per-service area pricing',
            'search_placeholder' => 'Search vendor or company',
            'items' => collect($paginator->items())
                ->map(function (Vendor $vendor) {
                    $vendor->loadMissing(['profile', 'user']);
                    $profile = $vendor->profile;

                    return [
                        'vendor_id' => $vendor->id,
                        'company_name' => $profile?->business_name,
                        'vendor_name' => $profile?->owner_name,
                        'email' => $profile?->email ?? $vendor->user?->email,
                        'logo_url' => $this->businessLogoUrl($vendor),
                        'services_area_pricing_endpoint' => '/api/admin/vendors/'.$vendor->id.'/services/area-pricing',
                        'products_area_pricing_endpoint' => '/api/admin/vendors/'.$vendor->id.'/products/area-pricing',
                    ];
                })
                ->values()
                ->all(),
            'pagination' => $this->pagination($paginator),
        ];
    }

    /**
     * Admin mobile — single vendor detail (header, KPIs, products with toggle metadata).
     *
     * @return array<string, mixed>
     */
    public function managementDetail(Vendor $vendor, Request $request): array
    {
        $vendor->loadMissing(['profile', 'user']);
        $profile = $vendor->profile;
        $metrics = $this->metrics->forVendor($vendor);
        $productStats = $this->productList->stats($vendor);

        // Prefer products that have real product media so page 1 is not all blank cards.
        if (! $request->filled('sort')) {
            $request->query->set('sort', 'has_image');
        }

        $paginator = $this->productList->paginate($vendor, $request);

        return [
            'vendor' => [
                'id' => $vendor->id,
                'business_name' => $profile?->business_name,
                'owner_name' => $profile?->owner_name,
                'email' => $profile?->email ?? $vendor->user?->email,
                'phone' => $profile?->phone ?? $vendor->user?->phone,
                'logo_url' => $this->businessLogoUrl($vendor),
                'status' => $vendor->status,
                'status_label' => $vendor->statusEnum()->label(),
                'status_display' => $vendor->statusEnum()->displayStatus(),
                'account_actions' => $this->accountActions($vendor),
            ],
            'summary' => [
                'total_revenue' => (float) ($metrics['revenue'] ?? 0),
                'total_revenue_formatted' => $this->formatAed((float) ($metrics['revenue'] ?? 0)),
                'total_products' => (int) ($productStats['total'] ?? 0),
                'enabled_products' => (int) ($productStats['active'] ?? 0),
                'disabled_products' => (int) ($productStats['disabled'] ?? 0),
                'draft_products' => (int) ($productStats['draft'] ?? 0),
                'out_of_stock_products' => (int) ($productStats['out_of_stock'] ?? 0),
            ],
            'products' => [
                'count' => $paginator->total(),
                'create' => [
                    'method' => 'POST',
                    'endpoint' => "/api/admin/vendors/{$vendor->id}/products",
                ],
                'items' => collect($paginator->items())
                    ->map(fn (VendorProduct $vp) => $this->formatProductItem($vendor, $vp))
                    ->values()
                    ->all(),
                'pagination' => $this->pagination($paginator),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatProductItem(Vendor $vendor, VendorProduct $vp): array
    {
        $vp->loadMissing([
            'product.primaryImage',
            'product.images',
            'product.firstImage',
            'product.variants',
            'inventory',
            'currentPrice',
        ]);
        $product = $vp->product;
        $this->healInventoryFromProductStock($vp);
        $price = (float) ($vp->currentPrice?->price ?? $product?->price ?? 0);
        $stock = (int) $vp->stockQuantity();
        $isEnabled = $vp->isAdminLive();

        // Same image source as GET /api/admin/vendors/{id}/products/{product_id}
        // (vendor_product.product.image_url / main_image / image_full_url).
        $catalogProduct = $this->vendorProducts->formatApiResponse($vp, forList: false)['product'] ?? null;
        $imageUrl = $this->absoluteProductImageUrl($catalogProduct)
            ?? $this->resolveProductImageUrl($product);
        $mainImage = is_array($catalogProduct['main_image'] ?? null)
            ? $catalogProduct['main_image']
            : null;

        return [
            'id' => $vp->id,
            'vendor_product_id' => $vp->id,
            'product_id' => $vp->product_id,
            'name' => $product?->name,
            'price' => round($price, 2),
            'price_formatted' => $this->formatAed($price),
            'stock' => $stock,
            'stock_quantity' => $stock,
            'status' => $vp->status,
            'product_status' => $product?->status,
            'disabled_by_admin' => (bool) $vp->disabled_by_admin,
            'is_enabled' => $isEnabled,
            'is_live' => $isEnabled,
            // Real product media only (same URLs as product detail API).
            'image_url' => $imageUrl,
            'image' => $imageUrl,
            'product_image_url' => $imageUrl,
            'main_image' => $mainImage,
            'product' => [
                'id' => $product?->id,
                'name' => $product?->name,
                'stock' => $stock,
                'image' => $catalogProduct['image'] ?? $product?->image,
                'image_url' => $imageUrl,
                'image_full_url' => $catalogProduct['image_full_url'] ?? $imageUrl,
                'main_image' => $mainImage,
                'status' => $product?->status,
            ],
            'can_toggle' => true,
            'actions' => [
                'show' => [
                    'method' => 'GET',
                    'endpoint' => "/api/admin/vendors/{$vendor->id}/products/{$vp->id}",
                ],
                'update' => [
                    'method' => 'POST',
                    'endpoint' => "/api/admin/vendors/{$vendor->id}/products/{$vp->id}",
                    'note' => 'JSON or multipart form-data. PUT also accepted.',
                ],
                'toggle' => [
                    'method' => 'POST',
                    'endpoint' => "/api/admin/vendors/{$vendor->id}/products/{$vp->id}/toggle",
                ],
                'delete' => [
                    'method' => 'DELETE',
                    'endpoint' => "/api/admin/vendors/{$vendor->id}/products/{$vp->id}",
                ],
            ],
        ];
    }

    private function formatManagementListItem(Vendor $vendor, ?array $metrics = null): array
    {
        $vendor->loadMissing(['profile', 'user']);
        $profile = $vendor->profile;
        $metrics ??= $this->metrics->emptyMetricsPublic();
        $revenue = (float) ($metrics['revenue'] ?? 0);

        return [
            'id' => $vendor->id,
            'vendor_id' => $vendor->id,
            'business_name' => $profile?->business_name,
            'owner_name' => $profile?->owner_name,
            'email' => $profile?->email ?? $vendor->user?->email,
            'phone' => $profile?->phone ?? $vendor->user?->phone,
            'logo_url' => $this->businessLogoUrl($vendor),
            'status' => $vendor->status,
            'status_label' => $vendor->statusEnum()->label(),
            'status_display' => $vendor->statusEnum()->displayStatus(),
            'products_count' => (int) ($metrics['total_products'] ?? 0),
            'active_count' => (int) ($metrics['active_products'] ?? 0),
            'revenue' => $revenue,
            'revenue_formatted' => $this->formatAed($revenue),
            'metrics' => $metrics,
            'detail' => [
                'method' => 'GET',
                'endpoint' => "/api/admin/vendors/{$vendor->id}/management",
            ],
        ];
    }

    private function businessLogoUrl(Vendor $vendor): ?string
    {
        $vendor->loadMissing('profile');

        return $vendor->profile?->logo_url ?? $vendor->logo_url;
    }

    /**
     * Legacy rows: vendor_inventory stuck at 0 while products.stock was updated.
     * Heal quietly so list stock matches what admins see on the product record.
     */
    private function healInventoryFromProductStock(VendorProduct $vp): void
    {
        $product = $vp->product;
        if ($product === null) {
            return;
        }

        $productStock = max(0, (int) ($product->stock ?? 0));
        if ($productStock <= 0) {
            return;
        }

        $inventory = $vp->inventory;
        if ($inventory === null) {
            $inventory = \App\Models\VendorInventory::create([
                'vendor_product_id' => $vp->id,
                'quantity' => $productStock,
                'low_stock_threshold' => 5,
            ]);
            $vp->setRelation('inventory', $inventory);

            return;
        }

        if ((int) $inventory->quantity <= 0) {
            $inventory->update(['quantity' => $productStock]);
            $vp->setRelation('inventory', $inventory->fresh());
        }
    }

    /**
     * Prefer full product media URL from catalog detail payload (no category fallback, strip ?w=).
     *
     * @param  array<string, mixed>|null  $catalogProduct
     */
    private function absoluteProductImageUrl(?array $catalogProduct): ?string
    {
        if ($catalogProduct === null) {
            return null;
        }

        foreach (['image_full_url', 'image_url', 'image'] as $key) {
            $value = $catalogProduct[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }
            if ($key === 'image' && preg_match('#^https?://#i', $value) !== 1) {
                $value = \App\Models\ProductImage::buildFullUrl($value);
            }
            if (! is_string($value) || $value === '') {
                continue;
            }
            $url = preg_replace('/([?&])w=\d+/', '', $value) ?? $value;
            $url = rtrim($url, '?&');

            if (str_contains($url, '/media/categories/')) {
                continue;
            }

            return $url !== '' ? $url : null;
        }

        $main = $catalogProduct['main_image']['image_url'] ?? $catalogProduct['main_image']['image_path'] ?? null;
        if (is_string($main) && $main !== '') {
            if (preg_match('#^https?://#i', $main) !== 1) {
                $main = \App\Models\ProductImage::buildFullUrl($main);
            }
            if (is_string($main) && $main !== '' && ! str_contains($main, '/media/categories/')) {
                return preg_replace('/([?&])w=\d+/', '', $main) ?: $main;
            }
        }

        return null;
    }

    /**
     * Resolve the product's own image only (no category/service fallback).
     * Tries primary → gallery → firstImage → legacy products.image.
     * Returns absolute /media/… URL via APP_URL (no ?w=), or null when none exist.
     */
    private function resolveProductImageUrl(?\App\Models\Product $product): ?string
    {
        if ($product === null) {
            return null;
        }

        $product->loadMissing(['primaryImage', 'images', 'firstImage']);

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

        foreach (array_values(array_unique($candidates)) as $path) {
            $url = \App\Models\ProductImage::buildFullUrl($path);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * Suspend / reactivate actions for the admin mobile vendor detail screen.
     *
     * @return array<string, mixed>
     */
    private function accountActions(Vendor $vendor): array
    {
        $endpoint = "/api/admin/vendors/{$vendor->id}/account-status";
        $canSuspend = $vendor->status === VendorStatus::Approved->value;
        $canActivate = $vendor->status === VendorStatus::Suspended->value;

        if ($canSuspend) {
            return [
                'can_update' => true,
                'action' => 'suspend',
                'method' => 'POST',
                'endpoint' => $endpoint,
                'label' => 'Suspend Vendor Account',
                'confirmation_message' => 'Are you sure you want to suspend this vendor account?',
            ];
        }

        if ($canActivate) {
            return [
                'can_update' => true,
                'action' => 'activate',
                'method' => 'POST',
                'endpoint' => $endpoint,
                'label' => 'Reactivate Vendor Account',
                'confirmation_message' => null,
            ];
        }

        return [
            'can_update' => false,
            'action' => null,
            'method' => 'POST',
            'endpoint' => $endpoint,
            'label' => null,
            'confirmation_message' => null,
        ];
    }

    private function vendorQuery(Request $request)
    {
        $sort = $request->query('sort', 'newest');

        return Vendor::with(['profile', 'user'])
            ->whereIn('status', [
                VendorStatus::Approved->value,
                VendorStatus::Suspended->value,
            ])
            ->when($request->query('status'), function ($query, $status) {
                if ($status === 'all') {
                    return $query;
                }

                return $query->where('status', $status);
            })
            ->when($request->query('search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->whereHas('profile', function ($pq) use ($search) {
                        $pq->where('business_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('owner_name', 'like', "%{$search}%");
                    })->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('email', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%");
                    });
                });
            })
            ->when($sort === 'oldest', fn ($query) => $query->oldest())
            ->when($sort === 'business', fn ($query) => $query
                ->leftJoin('vendor_profiles', 'vendors.id', '=', 'vendor_profiles.vendor_id')
                ->orderBy('vendor_profiles.business_name')
                ->select('vendors.*'))
            ->when(! in_array($sort, ['oldest', 'business'], true), fn ($query) => $query->latest());
    }

    private function formatAed(float $amount): string
    {
        return 'AED '.number_format($amount, 2);
    }

    /**
     * @return array<string, int>
     */
    private function pagination(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }
}
