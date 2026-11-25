<?php

namespace Tests\Feature\Push;

use App\Models\DevicePushToken;
use App\Models\User;
use App\Notifications\AdminNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminBroadcastSinglePushE2ETest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (class_exists(Role::class) && Schema::hasTable('roles')) {
            Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
            Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        }
    }

    public function test_admin_dashboard_broadcast_sends_one_expo_push_per_user(): void
    {
        if (! Schema::hasTable('admin_notification_broadcasts')) {
            $this->markTestSkipped('admin_notification_broadcasts migration not applied.');
        }

        config([
            'services.expo.enabled' => true,
            'services.expo.driver' => 'http',
        ]);
        Http::fake([
            'https://exp.host/*' => Http::response(['data' => [['status' => 'ok']]], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->assignRole('admin');
        $client = User::factory()->create(['role' => 'client']);
        $client->assignRole('client');

        foreach (['ExponentPushToken[client-dup-stale-one]', 'ExponentPushToken[client-dup-stale-two]'] as $index => $token) {
            DevicePushToken::create([
                'user_id' => $client->id,
                'token' => $token,
                'platform' => 'android',
                'last_used_at' => now()->subMinutes(5 - $index),
            ]);
        }

        $client->notify(new AdminNotification('Dashboard alert', 'Sent once from admin', [
            'broadcast_id' => 1,
        ]));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $payload = $request->data();
            $messages = is_array($payload) && array_is_list($payload) ? $payload : [$payload];

            return count($messages) === 1
                && ($messages[0]['title'] ?? '') === 'Dashboard alert'
                && ($messages[0]['to'] ?? '') === 'ExponentPushToken[client-dup-stale-two]';
        });
    }
}