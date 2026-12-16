<?php

namespace Tests\Feature\Admin;

use App\Enums\VendorStatus;
use App\Models\Category;
use App\Models\PriceInclusionOption;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Support\ProductAreaPricing;
use App\Support\ServiceAreaPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminPriceInclusionCatalogApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_admin_can_crud_price_inclusion_catalog_and_vendor_product_uses_new_chip(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/admin/catalog/price-inclusions')
            ->assertOk()
            ->assertJsonPath('data.total', 5)
            ->assertJsonStructure(['data' => ['items' => [['id', 'key', 'label', 'sort_order', 'is_active']]]]);

        $create = $this->withToken($token)
            ->postJson('/api/admin/catalog/price-inclusions', [
                'label' => 'Warranty',
                'key' => 'warranty',
            ])
            ->assertCreated()
            ->assertJsonPath('data.key', 'warranty')
            ->assertJsonPath('data.label', 'Warranty');

        $warrantyId = (int) $create->json('data.id');

        $this->withToken($token)
            ->putJson('/api/admin/catalog/price-inclusions/'.$warrantyId, [
                'label' => 'Extended warranty',
            ])
            ->assertOk()
            ->assertJsonPath('data.label', 'Extended warranty');

        $vendorUser = User::factory()->create(['role' => 'vendor']);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'status' => VendorStatus::Approved->value,
            'approved_at' => now(),
        ]);
        $category = Category::factory()->create(['vendor_id' => $vendor->id]);
        $product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'category_id' => $category->id,
            'type' => 'service',
            'status' => 'active',
        ]);

        ProductAreaPricing::save(
            $product,
            true,
            true,
            50,
            10,
            array_merge(ServiceAreaPricing::emptyIncludes(), ['warranty' => true]),
            true,
            false
        );

        $vendorToken = $vendorUser->createToken('v')->plainTextToken;

        $this->withToken($vendorToken)
            ->getJson('/api/vendor/products/'.$product->id.'/area-pricing')
            ->assertOk()
            ->assertJsonFragment(['key' => 'warranty', 'label' => 'Extended warranty', 'selected' => true]);

        $ids = PriceInclusionOption::query()->orderBy('sort_order')->pluck('id')->all();
        $reordered = array_reverse($ids);
        $this->withToken($token)
            ->postJson('/api/admin/catalog/price-inclusions/reorder', ['order' => $reordered])
            ->assertOk();

        $this->withToken($token)
            ->deleteJson('/api/admin/catalog/price-inclusions/'.$warrantyId)
            ->assertOk();

        $this->assertDatabaseMissing('price_inclusion_options', ['id' => $warrantyId]);

        $this->withToken($vendorToken)
            ->getJson('/api/vendor/products/'.$product->id.'/area-pricing')
            ->assertOk()
            ->assertJsonMissing(['key' => 'warranty']);
    }
}