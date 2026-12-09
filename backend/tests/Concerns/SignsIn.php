<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Device;
use App\Models\User;

trait SignsIn
{
    protected Device $device;

    protected string $deviceKey;

    protected function registerDevice(string $code = 'A1'): void
    {
        [$this->device, $this->deviceKey] = Device::register('HP '.$code, $code);
    }

    /** Masuk lewat API sungguhan; mengembalikan [user, token]. */
    protected function signIn(Role $role, ?string $username = null): array
    {
        if (! isset($this->device)) {
            $this->registerDevice();
        }

        $user = User::factory()->role($role)->create(['username' => $username ?? $role->value.'-user', 'pin' => '123456']);
        $token = $this->withHeader('X-Device-Key', $this->deviceKey)
            ->postJson('/api/login', ['username' => $user->username, 'pin' => '123456'])
            ->assertOk()
            ->json('token');

        return [$user, $token];
    }
}
