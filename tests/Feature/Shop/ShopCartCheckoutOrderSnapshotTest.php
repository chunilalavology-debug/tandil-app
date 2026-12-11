<?php

namespace Tests\Feature\Shop;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ShopCheckoutOrderService;
use App\Support\ProductAreaPricing;
use App\Support\ServiceAreaPricing;
use App\Support\ServiceTreePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ShopCartCheckoutOrderSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_logged_in_cart_checkout_persists_per_m2_area_and_palm_tree_on_order_item(): void
    {
        ServiceTreePricing::saveGlobal(true, 11, 22);

        $client = User::factory()->create(['role' => 'client']);
        $category = Category::factory()->create(['vendor_id' => null]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'price' => 100,
        ]);

        ProductAreaPricing::save(
            $product,
            false,
            true,
            0,
            20,
            ServiceAreaPricing::emptyIncludes(),
            true,
            false
        );

        Cart::create([
            'user_id' => $client->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'required_area' => 50,
            'area_pricing_mode' => ServiceAreaPricing::TYPE_PER_M2,
            'palm_tree_quantity' => 3,
        ]);

        $request = Request::create('/test', 'POST', [
            'full_name' => 'Client User',
            'phone_number' => '0500000000',
            'street_address' => 'Street 1',
            'city' => 'Dubai',
            'country' => 'AE',
        ]);
        $request->setUserResolver(fn () => $client);

        /** @var Order $order */
        $order = app(ShopCheckoutOrderService::class)->createLoggedInOrder($request, 'stripe');

        $this->assertInstanceOf(Order::class, $order);
        $item = $order->items()->first();
        $this->assertNotNull($item);
        $this->assertSame(ServiceAreaPricing::TYPE_PER_M2, $item->pricing_type);
        $this->assertEquals(50.0, (float) $item->required_area);
        $this->assertSame(3, (int) $item->palm_tree_quantity);
        $this->assertEquals(22.0, (float) $item->price_per_palm_tree);

        $apiFields = ServiceAreaPricing::orderItemApiFields($item);
        $this->assertNotNull($apiFields['pricing_breakdown']);
        $this->assertEquals(50.0, (float) $apiFields['pricing_breakdown']['area']);
        $this->assertEquals(22.0, (float) $apiFields['price_per_palm_tree']);

        $token = $client->createToken('t')->plainTextToken;
        $this->withToken($token)
            ->getJson('/api/shop/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.pricing_type', 'per_m2')
            ->assertJsonPath('data.items.0.required_area', 50)
            ->assertJsonPath('data.items.0.palm_tree_quantity', 3)
            ->assertJsonPath('data.items.0.price_per_palm_tree', 22)
            ->assertJsonPath('data.items.0.pricing_breakdown.area', 50);
    }

    public function test_cart_checkout_respects_fixed_area_pricing_mode_when_both_modes_enabled(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $category = Category::factory()->create(['vendor_id' => null]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
            'price' => 100,
        ]);

        ProductAreaPricing::save(
            $product,
            true,
            true,
            80,
            20,
            ServiceAreaPricing::emptyIncludes(),
            true,
            false
        );

        Cart::create([
            'user_id' => $client->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'area_pricing_mode' => ServiceAreaPricing::TYPE_FIXED,
            'required_area' => 99,
        ]);

        $request = Request::create('/test', 'POST', [
            'full_name' => 'Client User',
            'phone_number' => '0500000000',
            'street_address' => 'Street 1',
            'city' => 'Dubai',
            'country' => 'AE',
        ]);
        $request->setUserResolver(fn () => $client);

        $order = app(ShopCheckoutOrderService::class)->createLoggedInOrder($request, 'stripe');

        $item = $order->items()->first();
        $this->assertSame(ServiceAreaPricing::TYPE_FIXED, $item->pricing_type);
        $this->assertNull($item->required_area);
    }
}