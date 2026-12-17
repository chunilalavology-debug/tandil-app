<?php

namespace Tests\Feature\Admin;

use App\Enums\VendorOrderStatus;
use App\Models\AdminProductOrderFulfillment;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Admin\AdminProductOrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminProductOrderApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_admin_product_orders_list_status_and_otp_delivery(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $token = $admin->createToken('t')->plainTextToken;

        $client = User::factory()->create(['role' => 'client']);
        $address = UserAddress::create([
            'user_id' => $client->id,
            'type' => 'home',
            'full_name' => 'Client One',
            'phone_number' => '+971501234567',
            'street_address' => 'Villa 12, Al Barsha',
            'city' => 'Dubai',
            'state' => 'Dubai',
            'zip_code' => '00000',
            'country' => 'UAE',
            'is_default' => true,
        ]);
        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => null,
            'type' => 'product',
            'status' => 'active',
        ]);

        $order = Order::factory()->create([
            'user_id' => $client->id,
            'shipping_address_id' => $address->id,
            'payment_status' => 'paid',
            'order_status' => 'pending',
            'total_amount' => 189.5,
            'instant_order_fee' => 10,
            'package_id' => null,
            'booking_date' => '2026-12-15',
            'booking_slot' => '10:00 AM - 12:00 PM',
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 189.5,
            'subtotal' => 189.5,
            'booking_date' => '2026-12-15',
            'booking_slot' => '10:00 AM - 12:00 PM',
        ]);

        app(AdminProductOrderSyncService::class)->syncFromOrder($order->fresh('items.product'));

        $fulfillment = AdminProductOrderFulfillment::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($fulfillment);

        $this->withToken($token)
            ->getJson('/api/admin/product-orders')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.screen_title', 'Product Orders')
            ->assertJsonPath('data.summary.total', 1)
            ->assertJsonFragment(['order_id' => $order->id]);

        $this->withToken($token)
            ->getJson('/api/admin/product-orders/'.$fulfillment->id)
            ->assertOk()
            ->assertJsonPath('data.order.id', $fulfillment->id)
            ->assertJsonPath('data.order.fulfillment_type', 'admin_product')
            ->assertJsonPath('data.order.actions.can_print_invoice', true)
            ->assertJsonPath('data.order.actions.invoice_endpoint', '/api/admin/product-orders/'.$fulfillment->id.'/invoice')
            ->assertJsonPath('data.order.customer.address.street_address', 'Villa 12, Al Barsha')
            ->assertJsonPath('data.order.customer.address_display', fn ($v) => is_string($v) && str_contains($v, 'Al Barsha'))
            ->assertJsonPath('data.order.delivery.booking_date', '2026-12-15')
            ->assertJsonPath('data.order.delivery.booking_slot', '10:00 AM - 12:00 PM')
            ->assertJsonPath('data.order.order_info.delivery_date', '2026-12-15')
            ->assertJsonPath('data.order.order_info.delivery_time', '10:00 AM - 12:00 PM');

        $this->withToken($token)
            ->getJson('/api/admin/product-orders/'.$fulfillment->id.'/track')
            ->assertOk()
            ->assertJsonPath('data.fulfillment_type', 'admin_product')
            ->assertJsonStructure(['data' => ['timeline', 'tracking_layout']]);

        $invoice = $this->withToken($token)
            ->get('/api/admin/product-orders/'.$fulfillment->id.'/invoice?disposition=inline');
        $invoice->assertOk();
        $invoice->assertHeader('content-type', 'application/pdf');
        $body = $invoice->getContent();
        $this->assertStringStartsWith('%PDF', $body);
        $this->assertGreaterThan(2000, strlen($body), 'Invoice PDF should be non-trivial size');

        $download = $this->withToken($token)
            ->get('/api/admin/product-orders/'.$fulfillment->id.'/download');
        $download->assertOk();
        $download->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('attachment', strtolower((string) $download->headers->get('Content-Disposition')));
        $this->assertStringStartsWith('%PDF', $download->getContent());

        $this->withToken($token)
            ->get('/api/admin/product-orders/order_'.$order->id.'/invoice')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->withToken($token)
            ->postJson('/api/admin/product-orders/'.$fulfillment->id.'/status', [
                'status' => VendorOrderStatus::Confirmed->value,
            ])
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/admin/product-orders/'.$fulfillment->id.'/status', [
                'status' => VendorOrderStatus::Shipped->value,
            ])
            ->assertOk();

        $fulfillment->refresh();
        $this->assertNotEmpty($fulfillment->delivery_otp);

        $this->withToken($token)
            ->postJson('/api/admin/product-orders/'.$fulfillment->id.'/resend-delivery-otp')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.status', VendorOrderStatus::Shipped->value);

        $fulfillment->refresh();

        $this->withToken($token)
            ->postJson('/api/admin/product-orders/'.$fulfillment->id.'/confirm-delivery', [
                'otp' => $fulfillment->delivery_otp,
            ])
            ->assertOk()
            ->assertJsonPath('data.order.status', VendorOrderStatus::Delivered->value);
    }
}