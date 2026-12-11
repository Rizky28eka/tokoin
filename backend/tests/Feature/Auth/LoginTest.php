<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\Device;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerDevice();
        $this->withHeader('X-Device-Key', $this->deviceKey);
    }

    private function makeUser(string $pin = '123456', Role $role = Role::Cashier): User
    {
        return User::factory()->create([
            'username' => 'sari',
            'pin' => $pin,
            'role' => $role,
        ]);
    }

    public function test_login_with_correct_pin_returns_token_and_role(): void
    {
        $this->makeUser();

        $response = $this->postJson('/api/login', ['username' => 'sari', 'pin' => '123456']);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'username', 'role']])
            ->assertJsonPath('user.role', 'cashier')
            ->assertJsonMissingPath('user.pin');
    }

    public function test_login_tells_the_device_its_last_receipt_and_return_numbers_only(): void
    {
        $user = $this->makeUser();
        [$other] = Device::register('HP lain', 'Z9');
        foreach ([[$this->device, 'TKN-A1-20261209-0007'], [$other, 'TKN-Z9-20261209-0042']] as $i => [$device, $no]) {
            $shift = Shift::create(['client_id' => "s{$i}", 'user_id' => $user->id, 'device_id' => $device->id, 'opened_at' => now(), 'opening_float' => 0]);
            Sale::create(['client_id' => "c{$i}", 'receipt_no' => $no, 'device_id' => $device->id, 'shift_id' => $shift->id, 'user_id' => $user->id, 'sold_at' => now(), 'received_at' => now(),
                'subtotal' => 1, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => 1]);
        }

        $this->postJson('/api/login', ['username' => 'sari', 'pin' => '123456'])->assertOk()->assertJsonPath('last_numbers', ['TKN-A1-20261209-0007']);
    }

    public function test_pin_is_stored_hashed(): void
    {
        $user = $this->makeUser();

        $this->assertNotSame('123456', $user->getRawOriginal('pin'));
        $this->assertTrue(password_verify('123456', $user->getRawOriginal('pin')));
    }

    public function test_wrong_pin_is_rejected_without_revealing_which_part_failed(): void
    {
        $this->makeUser();

        $wrongPin = $this->postJson('/api/login', ['username' => 'sari', 'pin' => '000000']);
        $unknownUser = $this->postJson('/api/login', ['username' => 'nobody', 'pin' => '123456']);

        $wrongPin->assertStatus(422);
        $unknownUser->assertStatus(422);
        $this->assertSame($wrongPin->json('message'), $unknownUser->json('message'));
    }

    public function test_pin_must_be_four_to_eight_digits(): void
    {
        $this->makeUser();

        $this->postJson('/api/login', ['username' => 'sari', 'pin' => 'abcd'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson('/api/login', ['username' => 'sari', 'pin' => '12'])->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_user_is_locked_after_five_wrong_pins_even_with_correct_pin(): void
    {
        $this->makeUser();

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/login', ['username' => 'sari', 'pin' => '999999'])->assertStatus(422);
        }

        $locked = $this->postJson('/api/login', ['username' => 'sari', 'pin' => '123456']);

        $locked->assertStatus(423);
        $this->assertNotNull(User::where('username', 'sari')->first()->locked_until);
    }

    public function test_lock_expires_and_counter_resets_on_success(): void
    {
        $user = $this->makeUser();
        $user->update(['failed_pin_attempts' => 5, 'locked_until' => now()->subMinute()]);

        $this->postJson('/api/login', ['username' => 'sari', 'pin' => '123456'])->assertOk();

        $user->refresh();
        $this->assertSame(0, $user->failed_pin_attempts);
        $this->assertNull($user->locked_until);
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $user = $this->makeUser();
        $user->update(['is_active' => false]);

        $this->postJson('/api/login', ['username' => 'sari', 'pin' => '123456'])->assertStatus(422);
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 10) as $i) {
            $this->postJson('/api/login', ['username' => 'ghost', 'pin' => '000000']);
        }

        $this->postJson('/api/login', ['username' => 'ghost', 'pin' => '000000'])->assertStatus(429);
    }

    public function test_me_requires_token_and_logout_revokes_it(): void
    {
        $this->makeUser();
        $this->getJson('/api/me')->assertUnauthorized();

        $token = $this->postJson('/api/login', ['username' => 'sari', 'pin' => '123456'])->json('token');

        $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('username', 'sari');

        $this->withToken($token)->postJson('/api/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_login_without_a_registered_device_is_refused(): void
    {
        $this->makeUser();

        $this->withHeader('X-Device-Key', 'bukan-kunci-yang-benar')
            ->postJson('/api/login', ['username' => 'sari', 'pin' => '123456'])
            ->assertStatus(403);

        $this->withHeader('X-Device-Key', '')
            ->postJson('/api/login', ['username' => 'sari', 'pin' => '123456'])
            ->assertStatus(403);
    }

    public function test_lock_is_written_to_the_audit_log(): void
    {
        $this->makeUser();

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/login', ['username' => 'sari', 'pin' => '999999']);
        }

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.locked']);
    }
}
