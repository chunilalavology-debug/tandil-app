<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Api\Concerns\HandlesProductAreaPricingSave;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\ProductAreaPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Screen 2 — per admin-owned product/service area pricing (m² + fixed).
 *
 * GET  /api/admin/catalog/product-pricing
 * GET  /api/admin/catalog/products/{productId}/area-pricing
 * PUT|POST /api/admin/catalog/products/{productId}/area-pricing
 */
class AdminPlatformProductAreaPricingApiController extends Controller
{
    use HandlesProductAreaPricingSave;

    public function index(Request $request): JsonResponse
    {
        $type = strtolower(trim((string) $request->query('type', 'all')));
        $search = trim((string) $request->query('search', ''));

        $query = ProductAreaPricing::platformCatalogProductsQuery();

        if ($type !== 'all' && $type !== '') {
            ProductAreaPricing::applyCatalogPricingTypeFilter($query, $type);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        $products = $query->with(['services:id,name,vendor_id,converted_to_category_id', 'category:id,name'])->get();

        $items = $products
            ->map(fn (Product $product) => ProductAreaPricing::platformListItem($product))
            ->values()
            ->all();

        return ApiResponse::success('Admin catalog products for pricing retrieved.', [
            'screen_title' => 'Admin product pricing',
            'screen_description' => 'Admin catalog only — platform products/services you create (not vendor marketplace). Tree/palm add-ons: screen 1 settings API.',
            'applies_to' => 'admin_owned_catalog',
            'ownership' => 'admin_catalog',
            'tree_palm_endpoint' => '/api/admin/settings/tree-palm-pricing',
            'total' => count($items),
            'pagination' => null,
            'list_criteria' => [
                'vendor_id' => 'null_only',
                'status' => 'active',
                'type_filter' => $type === '' ? 'all' : $type,
                'search' => $search !== '' ? $search : null,
                'not_paginated' => true,
                'compare_with' => 'GET /api/admin/products lists every vendor + admin row and any status — counts will not match.',
                'includes' => 'Products linked to platform services (product_service), admin category SKUs, and standalone shop products. item_type=product for service-linked lines even when DB type=service.',
            ],
            'items' => $items,
        ]);
    }

    public function show(int $productId): JsonResponse
    {
        $product = ProductAreaPricing::resolvePlatformProduct($productId);

        return ApiResponse::success(
            'Admin catalog area pricing retrieved.',
            ProductAreaPricing::platformManagePayload($product)
        );
    }

    public function update(Request $request, int $productId): JsonResponse
    {
        $product = ProductAreaPricing::resolvePlatformProduct($productId);
        $validated = $this->validateProductAreaPricingSave($request, $product);
        $product = $this->persistProductAreaPricing($request, $product, $validated);

        return ApiResponse::success(
            'Area pricing saved for this admin listing.',
            ProductAreaPricing::platformManagePayload($product)
        );
    }
}