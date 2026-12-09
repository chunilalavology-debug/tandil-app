<?php

namespace Tests\Feature\Admin;

use App\Enums\VendorStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\Vendor;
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

        $listResponse = $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=product')
            ->assertOk()
            ->assertJsonPath('data.screen_title', 'Admin product pricing')
            ->assertJsonPath('data.ownership', 'admin_catalog')
            ->assertJsonFragment(['product_id' => $product->id, 'pricing_status' => 'not_set', 'vendor_id' => null]);

        $this->assertStringNotContainsString(
            '/api/vendor/',
            $listResponse->getContent(),
            'Admin catalog pricing list must not reference vendor APIs.'
        );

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

        $showResponse = $this->withToken($token)
            ->getJson('/api/admin/catalog/products/'.$product->id.'/area-pricing')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.ownership', 'admin_catalog')
            ->assertJsonPath('data.vendor_id', null)
            ->assertJsonPath('data.save_endpoint', '/api/admin/catalog/products/'.$product->id.'/area-pricing')
            ->assertJsonPath('data.enable_fixed_price', true)
            ->assertJsonPath('data.fixed_price', 100);

        $this->assertStringNotContainsString(
            '/api/vendor/',
            $showResponse->getContent(),
            'Admin catalog pricing form must not reference vendor APIs.'
        );

        $this->assertTrue(ProductAreaPricing::isConfigured($product->id));
    }

    public function test_catalog_pricing_list_includes_physical_and_null_type_shop_products(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $category = Category::factory()->create();

        $physical = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'physical',
            'status' => 'active',
            'name' => 'Legacy Physical SKU',
        ]);

        $legacy = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => null,
            'status' => 'active',
            'name' => 'Legacy Null Type SKU',
        ]);

        $platformService = Service::create([
            'name' => 'Landscaping',
            'slug' => 'landscaping-'.uniqid(),
            'is_active' => true,
        ]);

        $linkedLine = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'service',
            'status' => 'active',
            'name' => 'Line under landscaping service',
        ]);
        $linkedLine->services()->attach($platformService->id);

        $categoryOnly = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'name' => 'Category catalog SKU',
        ]);

        $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=all')
            ->assertOk()
            ->assertJsonFragment(['product_id' => $physical->id, 'item_type' => 'product'])
            ->assertJsonFragment(['product_id' => $legacy->id, 'item_type' => 'product'])
            ->assertJsonFragment([
                'product_id' => $linkedLine->id,
                'item_type' => 'product',
                'linked_services' => [['id' => $platformService->id, 'name' => 'Landscaping']],
            ])
            ->assertJsonFragment(['product_id' => $categoryOnly->id, 'item_type' => 'product']);

        $productOnly = $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=product')
            ->assertOk();

        $names = array_column($productOnly->json('data.items') ?? [], 'name');
        $this->assertContains('Legacy Physical SKU', $names);
        $this->assertContains('Legacy Null Type SKU', $names);
        $this->assertContains('Line under landscaping service', $names);
        $this->assertContains('Category catalog SKU', $names);
    }

    public function test_catalog_pricing_lists_all_admin_owned_products_without_service_or_category_gate(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $category = Category::factory()->create();
        $orphanCategorySku = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'name' => 'Orphan category SKU no pivot',
        ]);

        $secondAdminSku = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'simple',
            'status' => 'active',
            'name' => 'Second admin SKU same category',
        ]);

        $response = $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=all&status=all')
            ->assertOk();

        $names = array_column($response->json('data.items') ?? [], 'name');
        $this->assertContains('Orphan category SKU no pivot', $names);
        $this->assertContains('Second admin SKU same category', $names);
        $this->assertGreaterThanOrEqual(2, $response->json('data.total'));
    }

    public function test_catalog_pricing_excludes_vendor_category_and_vendor_service_links(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $adminCategory = Category::factory()->create(['vendor_id' => null]);
        $vendorUser = User::factory()->create(['role' => 'vendor']);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'status' => VendorStatus::Approved->value,
            'approved_at' => now(),
        ]);
        $vendorCategory = Category::factory()->create(['vendor_id' => $vendor->id]);

        $adminSku = Product::factory()->create([
            'category_id' => $adminCategory->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'name' => 'Admin category SKU',
        ]);

        $vendorCategorySku = Product::factory()->create([
            'category_id' => $vendorCategory->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'name' => 'Row in vendor category',
        ]);

        $vendorService = Service::create([
            'name' => 'Vendor landscaping',
            'slug' => 'vendor-land-'.uniqid(),
            'vendor_id' => $vendor->id,
            'is_active' => true,
        ]);
        $linkedToVendorService = Product::factory()->create([
            'category_id' => $adminCategory->id,
            'vendor_id' => null,
            'type' => 'service',
            'status' => 'active',
            'name' => 'Linked to vendor service pivot',
        ]);
        $linkedToVendorService->services()->attach($vendorService->id);

        $response = $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=all&status=all')
            ->assertOk();

        $names = array_column($response->json('data.items') ?? [], 'name');
        $this->assertContains('Admin category SKU', $names);
        $this->assertNotContains('Row in vendor category', $names);
        $this->assertNotContains('Linked to vendor service pivot', $names);
    }

    public function test_catalog_pricing_status_all_includes_draft_service_linked_product(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $category = Category::factory()->create(['vendor_id' => null]);
        $service = Service::create([
            'name' => 'Draft service parent',
            'slug' => 'draft-svc-'.uniqid(),
            'is_active' => true,
        ]);

        $draft = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'draft',
            'name' => 'Draft linked SKU',
        ]);
        $draft->services()->attach($service->id);

        $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=all&status=active')
            ->assertOk()
            ->assertJsonMissing(['name' => 'Draft linked SKU']);

        $this->withToken($token)
            ->getJson('/api/admin/catalog/product-pricing?type=all&status=all')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Draft linked SKU']);
    }
}