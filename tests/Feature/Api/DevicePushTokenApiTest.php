<?php

namespace Tests\Feature\Api;

use App\Models\DevicePushToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevicePushTokenApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_accepts_expo_push_token_alias_field(): void
    {
        $user = User::factory()->create(['role' => 'vendor']);
        $user->assignRole('vendor');
        $bearer = $user->createToken('test')->plainTextToken;

        $this->postJson('/api/auth/device-token', [
            'expo_push_token' => 'ExponentPushToken[alias-field-smoke-test-xx]',
            'platform' => 'android',
        ], [
            'Authorization' => 'Bearer '.$bearer,
            'Accept' => 'application/json',
        ])
            ->assertOk()
            ->assertJsonPath('data.platform', 'android');

        $this->assertDatabaseHas('device_push_tokens', [
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[alias-field-smoke-test-xx]',
        ]);
    }

    public function test_register_expo_android_device_token(): void
    {
        $user = User::factory()->create(['role' => 'client']);
        $user->assignRole('client');
        $bearer = $user->createToken('test')->plainTextToken;

        $this->postJson('/api/auth/device-token', [
            'token' => 'ExponentPushToken[android-api-test-token-value]',
            'platform' => 'android',
        ], [
            'Authorization' => 'Bearer '.$bearer,
            'Accept' => 'application/json',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.platform', 'android');

        $this->assertDatabaseHas('device_push_tokens', [
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[android-api-test-token-value]',
            'platform' => 'android',
        ]);
    }

    public function test_register_device_token_accepts_minimal_body(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->assignRole('admin');
        $bearer = $user->createToken('test')->plainTextToken;

        $this->postJson('/api/auth/device-token', [
            'token' => 'ExponentPushToken[minimal-body-smoke-test-token]',
            'platform' => 'ios',
        ], [
            'Authorization' => 'Bearer '.$bearer,
            'Accept' => 'application/json',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('device_push_tokens', [
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[minimal-body-smoke-test-token]',
            'platform' => 'ios',
            'app_version' => null,
            'locale' => null,
        ]);
    }

    public function test_authenticated_user_can_register_device_token(): void
    {
        $user = User::factory()->create(['role' => 'client']);
        $user->assignRole('client');
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->postJson('/api/auth/device-token', [
            'token' => 'fcm-token-abcdefghijklmnopqrstuvwxyz0123456789',
            'platform' => 'android',
            'device_id' => 'device-1',
            'app_version' => '1.0.0',
        ], [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('device_push_tokens', [
            'user_id' => $user->id,
            'token' => 'fcm-token-abcdefghijklmnopqrstuvwxyz0123456789',
            'platform' => 'android',
        ]);
    }

    public function test_token_moves_to_new_user_on_re_register(): void
    {
        $first = User::factory()->create(['role' => 'client']);
        $first->assignRole('client');
        $second = User::factory()->create(['role' => 'vendor']);
        $second->assignRole('vendor');

        DevicePushToken::create([
            'user_id' => $first->id,
            'token' => 'shared-fcm-token-abcdefghijklmnopqrstuvwxyz',
            'platform' => 'ios',
        ]);

        $bearer = $second->createToken('test')->plainTextToken;
        $this->postJson('/api/user/device-token', [
            'token' => 'shared-fcm-token-abcdefghijklmnopqrstuvwxyz',
            'platform' => 'ios',
        ], [
            'Authorization' => 'Bearer '.$bearer,
            'Accept' => 'application/json',
        ])->assertOk();

        $this->assertDatabaseMissing('device_push_tokens', [
            'user_id' => $first->id,
            'token' => 'shared-fcm-token-abcdefghijklmnopqrstuvwxyz',
        ]);
        $this->assertDatabaseHas('device_push_tokens', [
            'user_id' => $second->id,
            'token' => 'shared-fcm-token-abcdefghijklmnopqrstuvwxyz',
        ]);
    }

    public function test_user_can_delete_own_device_token(): void
    {
        $user = User::factory()->create(['role' => 'technician']);
        $user->assignRole('technician');
        DevicePushToken::create([
            'user_id' => $user->id,
            'token' => 'delete-me-fcm-token-abcdefghijklmnopqrstuv',
            'platform' => 'android',
        ]);

        $bearer = $user->createToken('test')->plainTextToken;
        $this->deleteJson('/api/auth/device-token', [
            'token' => 'delete-me-fcm-token-abcdefghijklmnopqrstuv',
        ], [
            'Authorization' => 'Bearer '.$bearer,
            'Accept' => 'application/json',
        ])->assertOk()->assertJsonPath('data.deleted', true);

        $this->assertDatabaseCount('device_push_tokens', 0);
    }

    public function test_guest_cannot_register_device_token(): void
    {
        $this->postJson('/api/auth/device-token', [
            'token' => 'fcm-token-abcdefghijklmnopqrstuvwxyz0123456789',
            'platform' => 'android',
        ])->assertStatus(401);
    }

    public function test_registering_new_token_prunes_stale_tokens_on_same_platform(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->assignRole('admin');
        DevicePushToken::create([
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[stale-android-token-old-reg]',
            'platform' => 'android',
        ]);

        $bearer = $user->createToken('test')->plainTextToken;
        $this->postJson('/api/auth/device-token', [
            'token' => 'ExponentPushToken[fresh-android-token-new-reg]',
            'platform' => 'android',
        ], [
            'Authorization' => 'Bearer '.$bearer,
            'Accept' => 'application/json',
        ])->assertOk();

        $this->assertDatabaseCount('device_push_tokens', 1);
        $this->assertDatabaseHas('device_push_tokens', [
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[fresh-android-token-new-reg]',
        ]);
    }
}
