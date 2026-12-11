<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class DeviceTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    public function test_owner_registers_a_device_and_key_is_shown_once_and_stored_hashed(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $response = $this->withToken($token)->postJson('/api/devices', ['name' => 'Tablet Kasir', 'code' => 'B2'])->assertCreated();

        $key = $response->json('device_key');
        $this->assertNotEmpty($key);
        $this->assertDatabaseMissing('devices', ['key_hash' => $key]);
        $this->assertNotNull(Device::findActiveByKey($key));
        $this->assertArrayNotHasKey('device_key', $this->withToken($token)->getJson('/api/devices')->json(0));
        $this->assertDatabaseHas('audit_logs', ['action' => 'device.registered']);
    }

    public function test_device_code_must_be_unique_and_well_formed(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->postJson('/api/devices', ['name' => 'X', 'code' => 'A1'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/devices', ['name' => 'X', 'code' => 'a-1'])->assertStatus(422);
    }

    public function test_revoked_device_is_rejected_on_the_next_request_and_cannot_log_in_again(): void
    {
        [, $ownerToken] = $this->signIn(Role::Owner);
        $ownerDeviceId = $this->device->id;

        $other = $this->withToken($ownerToken)->postJson('/api/devices', ['name' => 'HP Kasir', 'code' => 'C3'])->json();
        $cashier = User::factory()->role(Role::Cashier)->create(['username' => 'kasir', 'pin' => '123456']);
        $cashierToken = $this->withHeader('X-Device-Key', $other['device_key'])
            ->postJson('/api/login', ['username' => 'kasir', 'pin' => '123456'])->assertOk()->json('token');

        $this->withToken($cashierToken)->getJson('/api/me')->assertOk();

        $this->withToken($ownerToken)->postJson("/api/devices/{$other['id']}/revoke")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($cashierToken)->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'device_revoked');
        $this->withHeader('X-Device-Key', $other['device_key'])
            ->postJson('/api/login', ['username' => 'kasir', 'pin' => '123456'])->assertStatus(403);
        $this->assertDatabaseHas('audit_logs', ['action' => 'device.revoked']);

        // perangkat Owner tidak terpengaruh
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->getJson('/api/me')->assertOk();
        $this->assertNull(Device::find($ownerDeviceId)->revoked_at);
    }

    public function test_a_request_with_a_wrong_key_or_no_credentials_is_never_reported_as_revoked(): void
    {
        $this->registerDevice();

        $this->withHeader('X-Device-Key', $this->deviceKey)->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->withHeader('X-Device-Key', 'kunci-asing')->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    }

    public function test_deactivated_user_loses_access_immediately(): void
    {
        [, $ownerToken] = $this->signIn(Role::Owner);
        [$cashier, $cashierToken] = $this->signIn(Role::Cashier);

        $this->withToken($ownerToken)
            ->patchJson("/api/users/{$cashier->id}", ['is_active' => false, 'reason' => 'berhenti kerja'])->assertOk();
        $this->app['auth']->forgetGuards();

        // akun dinonaktifkan di perangkat yang masih sah: bukan pencabutan perangkat, jadi klien tidak boleh menghapus data lokal perangkat
        $this->withToken($cashierToken)->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    }
}
