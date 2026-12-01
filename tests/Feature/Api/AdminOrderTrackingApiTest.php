<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminOrderTrackingApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->assignRoleIfAvailable($this->admin, 'admin');
        $this->token = $this->admin->createToken('admin-order-tracking')->plainTextToken;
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

    public function test_admin_order_track_and_reports_return_lifecycle_and_field_report(): void
    {
        $client = User::factory()->create(['role' => 'client', 'name' => 'mohammed_saeed999']);
        $supervisor = User::factory()->create(['role' => 'supervisor', 'name' => 'Faisal Al-Nuaimi']);
        $technician = User::factory()->create(['role' => 'technician', 'name' => 'Rami Khoury']);
        foreach ([$client, $supervisor, $technician] as $user) {
            $this->assignRoleIfAvailable($user, $user->role);
        }

        $order = Order::factory()->create([
            'user_id' => $client->id,
            'order_status' => 'in_progress',
            'payment_status' => 'paid',
            'total_amount' => 123.50,
        ]);

        $product = Product::factory()->create([
            'category_id' => Category::factory()->create()->id,
            'type' => 'service',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 123.50,
            'subtotal' => 123.50,
        ]);

        $visit = Visit::factory()->create([
            'order_id' => $order->id,
            'supervisor_id' => $supervisor->id,
            'technician_id' => $technician->id,
            'status' => 'in_progress',
            'accepted_at' => now()->subHours(2),
            'started_at' => now()->subHour(),
        ]);

        Report::create([
            'visit_id' => $visit->id,
            'supervisor_id' => $supervisor->id,
            'technician_notes' => 'Completed full site maintenance.',
            'status' => 'pending',
        ]);

        $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];

        $this->getJson('/api/admin/orders/'.$order->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.endpoints.track', '/api/admin/orders/'.$order->id.'/track');

        $track = $this->getJson('/api/admin/orders/'.$order->id.'/track', $headers);
        $track->assertOk()
            ->assertJsonPath('data.lifecycle.total_stages', 7)
            ->assertJsonPath('data.assigned_technician.user.name', 'Rami Khoury')
            ->assertJsonFragment(['title' => 'Order Placed']);

        $this->assertNotEmpty($track->json('data.activity_history'));

        $this->getJson('/api/admin/orders/'.$order->id.'/reports', $headers)
            ->assertOk()
            ->assertJsonPath('data.status_cards.technician_report.status', 'submitted')
            ->assertJsonPath('data.technician_field_report.technician_notes', 'Completed full site maintenance.')
            ->assertJsonPath('data.supervisor_review.status', 'pending_review');

        $stats = $this->getJson('/api/admin/dashboard/order-statistics/orders?limit=5', $headers);
        $stats->assertOk();
        $row = collect($stats->json('data.total_orders.orders'))->firstWhere('id', $order->id);
        $this->assertSame('/api/admin/orders/'.$order->id.'/track', $row['actions']['tracking'] ?? null);

        $publicRef = $order->publicOrderNumber();
        $this->getJson('/api/admin/orders/'.$publicRef.'/track', $headers)
            ->assertOk()
            ->assertJsonPath('data.order_id', $order->id);
    }
}