<?php

namespace Tests\Feature\Admin;

use App\Enums\VendorStatus;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorProfile;
use App\Support\ServiceTreePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminVendorTreePalmPricingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_admin_can_get_and_update_vendor_tree_palm_pricing(): void
    {
        ['token' => $token, 'vendor' => $vendor] = $this->seedApprovedVendor();

        $this->withToken($token)
            ->getJson("/api/admin/vendors/{$vendor->id}/pricing/tree-palm")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.vendor_id', $vendor->id);

        $payload = [
            'show_on_client_products_services' => true,
            'price_per_tree' => 20,
            'price_per_palm_tree' => 20,
            'price_includes' => [
                'installation' => true,
                'labor' => true,
                'transportation' => true,
                'delivery' => true,
            ],
        ];

        $this->withToken($token)
            ->postJson("/api/admin/vendors/{$vendor->id}/pricing/tree-palm", $payload)
            ->assertOk()
            ->assertJsonPath('data.price_per_tree', 20)
            ->assertJsonPath('data.price_per_palm_tree', 20)
            ->assertJsonPath('data.show_on_client_products_services', true);

        $config = ServiceTreePricing::vendorConfig($vendor->id);
        $this->assertTrue($config['show_tree_options']);
        $this->assertSame(20.0, $config['price_per_tree']);
        $this->assertSame(20.0, $config['price_per_palm_tree']);
    }

    public function test_guest_cannot_access_admin_vendor_tree_palm_pricing(): void
    {
        ['vendor' => $vendor] = $this->seedApprovedVendor();

        $this->postJson("/api/admin/vendors/{$vendor->id}/pricing/tree-palm", [
            'show_on_client_products_services' => true,
        ])->assertUnauthorized();
    }

    /**
     * @return array{token: string, vendor: Vendor}
     */
    private function seedApprovedVendor(): array
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('admin');

        $vendorUser = User::factory()->create([
            'role' => 'vendor',
            'password' => Hash::make('password'),
        ]);

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'status' => VendorStatus::Approved->value,
            'approved_at' => now(),
        ]);
        VendorProfile::create([
            'vendor_id' => $vendor->id,
            'business_name' => 'Tree Palm Vendor',
            'owner_name' => 'Owner',
            'email' => $vendorUser->email,
            'phone' => '+971500000088',
        ]);

        return [
            'token' => $admin->createToken('test')->plainTextToken,
            'vendor' => $vendor,
        ];
    }
}