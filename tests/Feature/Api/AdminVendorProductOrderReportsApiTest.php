<?php

namespace Tests\Feature\Api;

use App\Enums\VendorOrderStatus;
use App\Enums\VendorStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorOrderMapping;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminVendorProductOrderReportsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->assignRoleIfAvailable($this->admin, 'admin');
        $this->token = $this->admin->createToken('admin-vendor-report')->plainTextToken;
    }

    private function assignRoleIfAvailable(User $user, string $role): void
    {
        try {
            if (class_exists(Role::class) && Schema::hasTable('roles')) {
                Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
                $user->assignRole($role);
            }
        } catch (\Throwable) {
        }
    }

    private function seedVendorProductOrder(): array
    {
        $vendorUser = User::factory()->create(['role' => 'vendor']);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'status' => VendorStatus::Approved->value,
            'approved_at' => now(),
        ]);
        VendorProfile::create([
            'vendor_id' => $vendor->id,
            'business_name' => 'Green Farms LLC',
            'owner_name' => 'Owner',
            'email' => $vendorUser->email,
        ]);

        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'vendor_id' => $vendor->id,
            'type' => 'product',
            'name' => 'mango',
            'price' => 100,
        ]);

        $order = Order::factory()->create([
            'order_status' => 'delivered',
            'payment_status' => 'paid',
            'payment_method' => 'stripe',
            'guest_full_name' => 'Client One',
            'guest_email' => 'client1@test.com',
            'guest_phone' => '2212122121',
            'total_amount' => 100,
            'subtotal_amount' => 100,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => 'mango',
            'quantity' => 1,
            'price' => 100,
            'subtotal' => 100,
        ]);

        $mapping = VendorOrderMapping::create([
            'order_id' => $order->id,
            'vendor_id' => $vendor->id,
            'status' => VendorOrderStatus::Delivered->value,
            'product_title' => 'mango',
            'subtotal' => 100,
            'tax_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 100,
            'tracking_number' => 'TRK-2024-0015',
        ]);

        return ['order' => $order, 'mapping' => $mapping];
    }

    public function test_admin_reports_include_vendor_order_summary_for_product_orders(): void
    {
        ['order' => $order, 'mapping' => $mapping] = $this->seedVendorProductOrder();
        $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];

        $response = $this->getJson('/api/admin/orders/'.$order->id.'/reports', $headers);

        $response->assertOk()
            ->assertJsonPath('data.report_kind', 'vendor_product_order_summary')
            ->assertJsonPath('data.fulfillment_type', 'product')
            ->assertJsonPath('data.uses_vendor_product_report', true)
            ->assertJsonPath('data.vendor_order_summary.vendor_name', 'Green Farms LLC')
            ->assertJsonPath('data.vendor_order_summary.products.0.name', 'mango')
            ->assertJsonPath('data.vendor_order_summary.order_information.tracking_number', 'TRK-2024-0015')
            ->assertJsonPath('data.can_view_combined', true);

        $pdfUrl = $response->json('data.vendor_order_summary.documents.order_summary_pdf');
        $this->assertNotEmpty($pdfUrl);

        $this->get('/api/admin/orders/'.$order->id.'/reports/vendor-order-summary?'
            .http_build_query(['vendor_order_mapping_id' => $mapping->id, 'type' => 'order']), $headers)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}