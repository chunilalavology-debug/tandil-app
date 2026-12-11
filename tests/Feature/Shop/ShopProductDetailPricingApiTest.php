<?php

namespace Tests\Feature\Shop;

use App\Enums\VendorStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorProfile;
use App\Support\ProductAreaPricing;
use App\Support\ServiceAreaPricing;
use App\Support\ServiceTreePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShopProductDetailPricingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_vendor_service_hides_area_pricing_until_per_service_08c_saved(): void
    {
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);

        $user = User::factory()->create(['role' => 'vendor']);
        $user->assignRole('vendor');
        $vendor = Vendor::create([
            'user_id' => $user->id,
            'status' => VendorStatus::Approved->value,
            'approved_at' => now(),
        ]);
        VendorProfile::create([
            'vendor_id' => $vendor->id,
            'business_name' => 'Test Vendor',
            'owner_name' => 'Owner',
            'email' => $user->email,
        ]);

        ServiceAreaPricing::saveVendorMultiselect(
            $vendor->id,
            true,
            true,
            300,
            70,
            ServiceAreaPricing::emptyIncludes(),
            true
        );

        $product = Product::factory()->create([
            'category_id' => Category::factory()->create()->id,
            'vendor_id' => $vendor->id,
            'type' => 'service',
            'name' => 'test services one',
            'price' => 300,
            'status' => 'active',
        ]);

        $this->getJson('/api/shop/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.show_area_pricing_on_client', false)
            ->assertJsonPath('data.show_area_pricing_mode_selector', false)
            ->assertJsonPath('data.show_per_m2_on_client', false)
            ->assertJsonPath('data.area_pricing_modes_available', []);
    }

    public function test_shop_product_show_includes_client_pricing_and_trees_section(): void
    {
        ServiceTreePricing::clearSchemaCache();
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);

        $user = User::factory()->create(['role' => 'vendor']);
        $user->assignRole('vendor');
        $vendor = Vendor::create([
            'user_id' => $user->id,
            'status' => VendorStatus::Approved->value,
            'approved_at' => now(),
        ]);
        VendorProfile::create([
            'vendor_id' => $vendor->id,
            'business_name' => 'Test Vendor',
            'owner_name' => 'Owner',
            'email' => $user->email,
        ]);

        ServiceAreaPricing::saveVendorMultiselect(
            $vendor->id,
            true,
            true,
            300,
            70,
            ServiceAreaPricing::emptyIncludes(),
            true
        );
        ServiceTreePricing::saveVendor($vendor->id, true, 50, 50);

        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => $vendor->id,
            'type' => 'service',
            'name' => 'test service name',
            'price' => 300,
            'status' => 'active',
        ]);

        ProductAreaPricing::save(
            $product,
            true,
            true,
            300,
            70,
            ServiceAreaPricing::emptyIncludes(),
            true,
            false
        );

        $this->getJson('/api/shop/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.name', 'test service name')
            ->assertJsonPath('data.show_on_client_products_services', true)
            ->assertJsonPath('data.show_area_pricing_on_client', true)
            ->assertJsonPath('data.show_tree_palm_on_client', true)
            ->assertJsonPath('data.pricing_type', 'multi')
            ->assertJsonPath('data.price_per_m2', 70)
            ->assertJsonPath('data.show_tree_options', true)
            ->assertJsonPath('data.tree_pricing.trees.unit_price', 50)
            ->assertJsonPath('data.trees_and_palm_trees.visible', true)
            ->assertJsonPath('data.trees_and_palm_trees.section_title', 'Trees & palm trees')
            ->assertJsonPath('data.trees_and_palm_trees.tree_pricing.palm_trees.unit_price', 50)
            ->assertJsonPath('data.client_pricing.visibility.show_on_client_products_services', true)
            ->assertJsonPath('data.client_pricing.trees_and_palm_trees.visible', true)
            ->assertJsonPath('data.client_pricing.area_pricing_options.per_m2.price_per_m2', 70);
    }

    public function test_admin_platform_product_detail_uses_catalog_area_pricing_and_global_tree_palm(): void
    {
        ServiceTreePricing::clearSchemaCache();
        ServiceTreePricing::saveGlobal(true, 40, 55);

        $category = Category::factory()->create(['vendor_id' => null]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'name' => 'Admin category interlock',
            'price' => 120,
            'status' => 'active',
        ]);

        ProductAreaPricing::save(
            $product,
            true,
            true,
            150,
            25,
            ServiceAreaPricing::emptyIncludes(),
            true,
            false
        );

        $this->getJson('/api/shop/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.show_area_pricing_on_client', true)
            ->assertJsonPath('data.show_tree_palm_on_client', true)
            ->assertJsonPath('data.pricing_type', 'multi')
            ->assertJsonPath('data.price_per_m2', 25)
            ->assertJsonPath('data.trees_and_palm_trees.tree_pricing.palm_trees.unit_price', 55)
            ->assertJsonPath('data.trees_and_palm_trees.tree_pricing.trees.unit_price', 40)
            ->assertJsonPath('data.client_pricing.visibility.show_area_pricing_on_client', true)
            ->assertJsonPath('data.client_pricing.trees_and_palm_trees.visible', true);
    }

    public function test_admin_platform_hides_area_pricing_when_per_product_client_toggle_off(): void
    {
        ServiceTreePricing::saveGlobal(false, 40, 55);

        $category = Category::factory()->create(['vendor_id' => null]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'service',
            'name' => 'Admin hidden area service',
            'price' => 200,
            'status' => 'active',
        ]);

        ProductAreaPricing::save(
            $product,
            true,
            true,
            300,
            70,
            ServiceAreaPricing::emptyIncludes(),
            false,
            false
        );

        $this->getJson('/api/shop/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.show_area_pricing_on_client', false)
            ->assertJsonPath('data.show_tree_palm_on_client', false)
            ->assertJsonPath('data.show_area_pricing_mode_selector', false)
            ->assertJsonPath('data.price_per_m2', null)
            ->assertJsonPath('data.trees_and_palm_trees.visible', false)
            ->assertJsonPath('data.client_pricing.visibility.show_on_client_products_services', false);
    }

    public function test_shop_order_detail_includes_show_on_client_on_items(): void
    {
        ServiceTreePricing::saveGlobal(true, 10, 20);

        $client = User::factory()->create(['role' => 'client']);
        $category = Category::factory()->create(['vendor_id' => null]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'service',
            'status' => 'active',
            'price' => 100,
        ]);

        ProductAreaPricing::save(
            $product,
            true,
            true,
            80,
            15,
            ServiceAreaPricing::emptyIncludes(),
            true,
            false
        );

        $order = Order::factory()->create([
            'user_id' => $client->id,
            'payment_status' => 'paid',
            'package_id' => null,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 100,
            'subtotal' => 100,
        ]);

        $token = $client->createToken('t')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/shop/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.show_on_client_products_services', true)
            ->assertJsonPath('data.items.0.product.show_on_client_products_services', true)
            ->assertJsonPath('data.items.0.show_tree_palm_on_client', true)
            ->assertJsonPath('data.items.0.catalog_pricing.price_per_m2', 15)
            ->assertJsonPath('data.items.0.catalog_pricing.tree_pricing.palm_trees.unit_price', 20)
            ->assertJsonPath('data.items.0.product.catalog_pricing.enable_per_m2', true);
    }
}
