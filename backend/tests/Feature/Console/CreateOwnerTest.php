<?php

namespace Tests\Feature\Console;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateOwnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_the_first_owner(): void
    {
        $this->artisan('tokoin:create-owner', ['username' => 'bu-tini', '--name' => 'Bu Tini'])
            ->expectsQuestion('PIN (4-8 digit)', '482913')
            ->assertSuccessful();

        $owner = User::where('username', 'bu-tini')->firstOrFail();
        $this->assertSame(Role::Owner, $owner->role);
        $this->assertTrue(password_verify('482913', $owner->getRawOriginal('pin')));
    }

    public function test_refuses_a_second_owner(): void
    {
        User::factory()->role(Role::Owner)->create();

        $this->artisan('tokoin:create-owner', ['username' => 'lain', '--name' => 'Lain'])
            ->expectsOutputToContain('sudah ada')
            ->assertFailed();

        $this->assertSame(1, User::count());
    }

    public function test_rejects_a_weak_pin(): void
    {
        $this->artisan('tokoin:create-owner', ['username' => 'bu-tini', '--name' => 'Bu Tini'])
            ->expectsQuestion('PIN (4-8 digit)', 'abc')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }
}
