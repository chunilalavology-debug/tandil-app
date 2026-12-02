<?php

namespace Tests\Feature\Api;

use App\Models\Area;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupervisorReportEditApiTest extends TestCase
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

    public function test_supervisor_can_save_notes_and_recommendations_on_report(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisor']);
        $technician = User::factory()->create(['role' => 'technician']);
        $this->assignRoleIfAvailable($supervisor, 'supervisor');
        $this->assignRoleIfAvailable($technician, 'technician');

        $area = Area::factory()->create(['is_active' => true]);
        $area->supervisors()->attach($supervisor->id);

        $visit = Visit::factory()->create([
            'area_id' => $area->id,
            'supervisor_id' => $supervisor->id,
            'technician_id' => $technician->id,
            'status' => 'in_progress',
        ]);

        $report = Report::create([
            'visit_id' => $visit->id,
            'supervisor_id' => $supervisor->id,
            'technician_notes' => 'Field notes from technician.',
            'status' => 'pending',
        ]);

        $token = $supervisor->createToken('sup-report-edit')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $this->putJson('/api/supervisor/reports/'.$report->id, [
            'notes' => 'Supervisor review notes.',
            'recommendations' => ['Needs Fertilizer', 'Needs Watering'],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.supervisor_notes', 'Supervisor review notes.')
            ->assertJsonPath('data.recommendations', ['Needs Fertilizer', 'Needs Watering']);

        $this->getJson('/api/supervisor/reports/'.$report->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.supervisor_notes', 'Supervisor review notes.')
            ->assertJsonCount(5, 'data.recommendation_options');
    }
}