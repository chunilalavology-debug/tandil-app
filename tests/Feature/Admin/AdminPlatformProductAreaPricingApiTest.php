<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\ProductAreaPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminPlatformProductAreaPricingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_admin_can_list_and_save_platform_product_area_pricing(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'name' => 'Outdoor Interlock Tiles',
        ]);

        $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=product')
            ->assertOk()
            ->assertJsonPath('data.screen_title', 'Admin product pricing')
            ->assertJsonFragment(['product_id' => $product->id, 'pricing_status' => 'not_set']);

        $this->withToken($token)
            ->postJson('/api/admin/catalog/products/'.$product->id.'/area-pricing', [
                'show_on_client_products_services' => true,
                'enable_fixed_price' => true,
                'enable_per_m2' => true,
                'require_area_before_checkout' => true,
                'fixed_price' => 100,
                'per_m2_price' => 20,
                'price_includes' => [
                    'materials' => true,
                    'installation' => true,
                    'labor' => true,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.enable_per_m2', true)
            ->assertJsonPath('data.per_m2_price', 20);

        $this->assertTrue(ProductAreaPricing::isConfigured($product->id));
    }
}