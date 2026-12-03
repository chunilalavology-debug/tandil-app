<?php

namespace Tests\Feature\Api;

use App\Models\Area;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\Visit;
use App\Support\ShopOrderDeletionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminOrderDeleteRemovesSupervisorVisitTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_bulk_delete_order_removes_linked_visit_from_supervisor_assignments(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisor']);
        $this->assignRoleIfAvailable($supervisor, 'supervisor');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->assignRoleIfAvailable($admin, 'admin');

        $area = Area::factory()->create(['is_active' => true]);
        $area->supervisors()->attach($supervisor->id);

        $order = Order::factory()->create(['order_status' => 'confirmed', 'payment_status' => 'paid']);
        $item = OrderItem::factory()->create(['order_id' => $order->id]);

        $visit = Visit::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'supervisor_id' => $supervisor->id,
            'area_id' => $area->id,
            'status' => 'pending',
            'notes' => '[SHOP-ORDER:'.$order->id.']',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/supervisor/assignments?per_page=20')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $visit->id);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/orders/bulk-delete', ['ids' => [$order->id]])
            ->assertOk()
            ->assertJsonPath('data.visits_deleted', 1);

        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertDatabaseMissing('visits', ['id' => $visit->id]);

        $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/supervisor/assignments?per_page=20')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');
    }

    public function test_orphan_visit_hidden_and_purgeable_after_order_removed(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisor']);
        $this->assignRoleIfAvailable($supervisor, 'supervisor');
        $area = Area::factory()->create(['is_active' => true]);
        $area->supervisors()->attach($supervisor->id);

        $order = Order::factory()->create();
        $visit = Visit::create([
            'order_id' => $order->id,
            'supervisor_id' => $supervisor->id,
            'area_id' => $area->id,
            'status' => 'pending',
            'notes' => '[SHOP-ORDER:'.$order->id.']',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        $order->delete();
        $visit->refresh();
        $this->assertNull($visit->order_id, 'DB nullOnDelete leaves orphan visit row');

        $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/supervisor/assignments?per_page=20')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $deleted = app(ShopOrderDeletionService::class)->purgeOrphanShopVisits();
        $this->assertSame(1, $deleted);
        $this->assertDatabaseMissing('visits', ['id' => $visit->id]);
    }
}