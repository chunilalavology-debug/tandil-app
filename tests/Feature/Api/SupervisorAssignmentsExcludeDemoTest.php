<?php

namespace Tests\Feature\Api;

use App\Models\Area;
use App\Models\Order;
use App\Models\User;
use App\Models\Visit;
use App\Support\SupervisorDemoVisitExclusion;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupervisorAssignmentsExcludeDemoTest extends TestCase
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

    public function test_assignments_list_excludes_dummy_sup_assign_visits(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisor']);
        $supervisor->role = 'supervisor';
        $supervisor->save();
        $this->assignRoleIfAvailable($supervisor, 'supervisor');

        $area = Area::factory()->create(['is_active' => true]);
        $area->supervisors()->attach($supervisor->id);

        $real = Visit::create([
            'supervisor_id' => $supervisor->id,
            'area_id' => $area->id,
            'status' => 'pending',
            'notes' => 'Real farm job',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        Visit::create([
            'supervisor_id' => $supervisor->id,
            'area_id' => $area->id,
            'status' => 'pending',
            'notes' => '[DUMMY-SUP-ASSIGN] Fake demo task',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        $order = Order::factory()->create([
            'special_instructions' => '[SEED-SAFE-ORDER-123] demo',
            'payment_status' => 'paid',
        ]);

        Visit::create([
            'supervisor_id' => $supervisor->id,
            'area_id' => $area->id,
            'order_id' => $order->id,
            'status' => 'pending',
            'notes' => '[SHOP-ORDER:'.$order->id.']',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        $response = $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/supervisor/assignments?per_page=20');
        $response->assertOk();

        $ids = collect($response->json('data.data', []))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($ids->contains((int) $real->id));
        $this->assertCount(1, $ids);

        $seedOnly = Order::factory()->create([
            'special_instructions' => null,
            'payment_reference' => 'seed_safe_abc123',
            'payment_status' => 'paid',
        ]);
        Visit::create([
            'supervisor_id' => $supervisor->id,
            'area_id' => $area->id,
            'order_id' => $seedOnly->id,
            'status' => 'pending',
            'notes' => 'Product | Order Service Visit | Abu Dhabi',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        $again = $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/supervisor/assignments?per_page=20');
        $again->assertOk();
        $idsAgain = collect($again->json('data.data', []))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertCount(1, $idsAgain);
        $this->assertTrue($idsAgain->contains((int) $real->id));
    }

    public function test_purge_removes_seed_marker_visits(): void
    {
        $order = Order::factory()->create([
            'special_instructions' => '[SEED-SAFE-ORDER-test] remove me',
        ]);

        Visit::create([
            'order_id' => $order->id,
            'status' => 'pending',
            'notes' => '[SHOP-ORDER:'.$order->id.']',
            'scheduled_date' => Carbon::today()->toDateString(),
        ]);

        $result = SupervisorDemoVisitExclusion::purgeFromDatabase();
        $this->assertGreaterThanOrEqual(1, $result['visits_deleted']);
        $this->assertGreaterThanOrEqual(1, $result['orders_deleted']);
    }
}