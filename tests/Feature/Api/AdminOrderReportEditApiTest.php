<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminOrderReportEditApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->assignRoleIfAvailable($this->admin, 'admin');
        $this->token = $this->admin->createToken('admin-order-reports-edit')->plainTextToken;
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

    private function seedServiceOrderWithReport(): Order
    {
        $client = User::factory()->create(['role' => 'client']);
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
        ]);

        Report::create([
            'visit_id' => $visit->id,
            'supervisor_id' => $supervisor->id,
            'technician_notes' => 'Original technician notes.',
            'status' => 'pending',
        ]);

        return $order;
    }

    public function test_admin_can_update_order_status_and_edit_reports_then_send_to_client(): void
    {
        $order = $this->seedServiceOrderWithReport();
        $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];

        $this->getJson('/api/admin/orders/'.$order->id.'/reports', $headers)
            ->assertOk()
            ->assertJsonPath('data.admin_actions.update_order_status', 'PATCH /api/admin/orders/'.$order->id.'/status')
            ->assertJsonPath('data.service_status.order_status', 'in_progress');

        $this->patchJson('/api/admin/orders/'.$order->id.'/status', ['order_status' => 'completed'], $headers)
            ->assertOk()
            ->assertJsonPath('data.order_status', 'completed');

        Storage::fake('public');

        $this->putJson('/api/admin/orders/'.$order->id.'/reports/technician', [
            'notes' => 'Admin edited technician remarks.',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.reports_screen.technician_field_report.technician_notes', 'Admin edited technician remarks.');

        $this->put('/api/admin/orders/'.$order->id.'/reports/technician', [
            'notes' => 'With before photo',
        ], array_merge($headers, [
            'before_photo' => UploadedFile::fake()->image('before.jpg'),
        ]))
            ->assertOk();

        $this->putJson('/api/admin/orders/'.$order->id.'/reports/supervisor', [
            'notes' => 'Admin verified quality.',
            'recommendations' => ['Needs Fertilizer', 'Needs Pruning'],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.reports_screen.supervisor_review.recommendations', ['Needs Fertilizer', 'Needs Pruning']);

        $this->postJson('/api/admin/orders/'.$order->id.'/reports/send-to-client', [
            'status' => 'sent_to_client',
            'supervisor_notes' => 'Released to client with admin notes.',
            'recommendations' => ['Needs Watering'],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'sent_to_client')
            ->assertJsonPath('data.client_report.supervisor_notes', 'Released to client with admin notes.')
            ->assertJsonPath('data.client_report.recommendations', ['Needs Watering'])
            ->assertJsonPath('data.reports_screen.status_cards.client_report.status', 'sent');

        $this->postJson('/api/admin/orders/'.$order->id.'/reports/send-to-client', [
            'status' => 'sent_to_client',
            'supervisor_notes' => 'x',
            'notes' => 'not allowed',
        ], $headers)
            ->assertStatus(422);
    }
}