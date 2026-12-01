<?php

namespace Tests\Feature\Seeders;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\AdminAbuDhabiBananaOrderSeeder;
use Database\Seeders\FixedUsersOnlySeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServicesCategoriesAndProductsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AdminAbuDhabiBananaOrderSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_abu_dhabi_banana_order_for_admin_tracking_apis(): void
    {
        $this->seed([
            RoleSeeder::class,
            RolePermissionSeeder::class,
            FixedUsersOnlySeeder::class,
            ServicesCategoriesAndProductsSeeder::class,
        ]);

        Artisan::call('db:seed', ['--class' => AdminAbuDhabiBananaOrderSeeder::class]);

        $order = Order::query()
            ->where('special_instructions', 'like', '%'.AdminAbuDhabiBananaOrderSeeder::DEMO_MARKER.'%')
            ->first();

        $this->assertNotNull($order);
        $this->assertSame('in_progress', $order->order_status);
        $this->assertSame('Abu Dhabi', $order->guest_city);

        $admin = User::query()->where('email', 'admin@tandil.com')->first();
        $token = $admin->createToken('qa')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $this->getJson('/api/admin/orders/'.$order->id, $headers)->assertOk();
        $this->getJson('/api/admin/orders/'.$order->id.'/track', $headers)
            ->assertOk()
            ->assertJsonPath('data.assigned_technician.user.name', 'Rami Khoury');
        $this->getJson('/api/admin/orders/'.$order->id.'/reports', $headers)
            ->assertOk()
            ->assertJsonPath('data.status_cards.technician_report.status', 'submitted');

        $buckets = $this->getJson('/api/admin/dashboard/order-statistics/orders?limit=20', $headers);
        $buckets->assertOk();
        $row = collect($buckets->json('data.in_progress_orders.orders'))->firstWhere('id', $order->id);
        $this->assertNotNull($row);
        $this->assertSame('/api/admin/orders/'.$order->id.'/track', $row['actions']['tracking'] ?? null);

        Artisan::call('db:seed', ['--class' => AdminAbuDhabiBananaOrderSeeder::class]);
        $this->assertSame(1, Order::query()
            ->where('special_instructions', 'like', '%'.AdminAbuDhabiBananaOrderSeeder::DEMO_MARKER.'%')
            ->count());
    }
}