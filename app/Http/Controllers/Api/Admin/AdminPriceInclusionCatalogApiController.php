<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\PriceInclusionOption;
use App\Support\PriceInclusionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin CRUD for global "Price includes" chips (area-pricing on admin + vendor products).
 *
 * GET    /api/admin/catalog/price-inclusions
 * POST   /api/admin/catalog/price-inclusions
 * PUT    /api/admin/catalog/price-inclusions/{id}
 * DELETE /api/admin/catalog/price-inclusions/{id}
 * POST   /api/admin/catalog/price-inclusions/reorder
 */
class AdminPriceInclusionCatalogApiController extends Controller
{
    public function index(): JsonResponse
    {
        if (! PriceInclusionCatalog::tableReady()) {
            return ApiResponse::error('Price inclusion catalog is not available. Run migrations.', 503);
        }

        $items = PriceInclusionOption::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PriceInclusionOption $row) => $this->formatRow($row))
            ->values()
            ->all();

        return ApiResponse::success('Price inclusion options retrieved.', [
            'screen_title' => 'Price includes catalog',
            'screen_description' => 'Manage chips shown under “Price includes” on admin and vendor product area-pricing screens.',
            'applies_to' => 'admin_and_vendor_area_pricing',
            'items' => $items,
            'total' => count($items),
            'usage' => [
                'per_product_selection' => 'Send price_includes.{key}=true|false on area-pricing save (admin catalog or vendor product endpoints).',
                'admin_area_pricing' => '/api/admin/catalog/products/{productId}/area-pricing',
                'vendor_area_pricing' => '/api/vendor/products/{productId}/area-pricing',
                'admin_vendor_area_pricing' => '/api/admin/vendors/{vendorId}/products/{productId}/area-pricing',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! PriceInclusionCatalog::tableReady()) {
            return ApiResponse::error('Price inclusion catalog is not available. Run migrations.', 503);
        }

        $validated = $request->validate([
            'label' => 'required|string|max:120',
            'key' => 'nullable|string|max:64|regex:/^[a-z][a-z0-9_]*$/',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ], [
            'key.regex' => 'Key must be lowercase letters, numbers, and underscores, starting with a letter.',
        ]);

        $key = isset($validated['key']) && $validated['key'] !== ''
            ? strtolower(trim((string) $validated['key']))
            : PriceInclusionOption::generateUniqueKey((string) $validated['label']);

        if (PriceInclusionOption::query()->where('key', $key)->exists()) {
            throw ValidationException::withMessages(['key' => ['This key already exists.']]);
        }

        $maxSort = (int) PriceInclusionOption::query()->max('sort_order');
        $row = PriceInclusionOption::create([
            'key' => $key,
            'label' => trim((string) $validated['label']),
            'sort_order' => (int) ($validated['sort_order'] ?? ($maxSort + 1)),
            'is_active' => array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : true,
        ]);

        return ApiResponse::success('Price inclusion option created.', $this->formatRow($row), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (! PriceInclusionCatalog::tableReady()) {
            return ApiResponse::error('Price inclusion catalog is not available. Run migrations.', 503);
        }

        $row = PriceInclusionOption::query()->find($id);
        if ($row === null) {
            return ApiResponse::error('Price inclusion option not found.', 404);
        }

        $validated = $request->validate([
            'label' => 'sometimes|required|string|max:120',
            'sort_order' => 'sometimes|integer|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        if (array_key_exists('label', $validated)) {
            $row->label = trim((string) $validated['label']);
        }
        if (array_key_exists('sort_order', $validated)) {
            $row->sort_order = (int) $validated['sort_order'];
        }
        if (array_key_exists('is_active', $validated)) {
            $row->is_active = (bool) $validated['is_active'];
        }
        $row->save();

        return ApiResponse::success('Price inclusion option updated.', $this->formatRow($row->fresh()));
    }

    public function destroy(int $id): JsonResponse
    {
        if (! PriceInclusionCatalog::tableReady()) {
            return ApiResponse::error('Price inclusion catalog is not available. Run migrations.', 503);
        }

        $row = PriceInclusionOption::query()->find($id);
        if ($row === null) {
            return ApiResponse::error('Price inclusion option not found.', 404);
        }

        $activeCount = PriceInclusionOption::query()->where('is_active', true)->count();
        if ($row->is_active && $activeCount <= 1) {
            throw ValidationException::withMessages([
                'id' => ['At least one active price inclusion option must remain.'],
            ]);
        }

        $row->delete();

        return ApiResponse::success('Price inclusion option deleted.', ['id' => $id]);
    }

    public function reorder(Request $request): JsonResponse
    {
        if (! PriceInclusionCatalog::tableReady()) {
            return ApiResponse::error('Price inclusion catalog is not available. Run migrations.', 503);
        }

        $validated = $request->validate([
            'order' => 'required|array|min:1',
            'order.*' => 'integer|distinct|exists:price_inclusion_options,id',
        ]);

        $sort = 0;
        foreach ($validated['order'] as $optionId) {
            PriceInclusionOption::query()->where('id', (int) $optionId)->update(['sort_order' => $sort++]);
        }

        PriceInclusionCatalog::flushCache();

        return $this->index();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRow(PriceInclusionOption $row): array
    {
        return [
            'id' => (int) $row->id,
            'key' => (string) $row->key,
            'label' => (string) $row->label,
            'sort_order' => (int) $row->sort_order,
            'is_active' => (bool) $row->is_active,
            'label_slug' => Str::slug($row->label),
        ];
    }
}