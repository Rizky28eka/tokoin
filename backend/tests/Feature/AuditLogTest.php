<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    public function test_log_rejects_update_and_delete(): void
    {
        $log = AuditLog::create(['action' => 'test.action']);

        try {
            $log->update(['action' => 'diubah']);
            $this->fail('Update seharusnya ditolak.');
        } catch (LogicException) {
            $this->assertSame('test.action', $log->fresh()->action);
        }

        try {
            $log->delete();
            $this->fail('Delete seharusnya ditolak.');
        } catch (LogicException) {
            $this->assertNotNull(AuditLog::find($log->id));
        }
    }

    public function test_sensitive_actions_record_who_what_why(): void
    {
        [$owner, $token] = $this->signIn(Role::Owner);

        $created = $this->withToken($token)->postJson('/api/users', [
            'name' => 'Budi', 'username' => 'budi', 'pin' => '4321', 'role' => 'cashier',
        ])->assertCreated()->json();

        $this->withToken($token)->patchJson("/api/users/{$created['id']}", [
            'role' => 'manager', 'reason' => 'dipercaya jaga toko',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'user.created', 'user_id' => $owner->id, 'subject_id' => $created['id']]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.updated', 'user_id' => $owner->id, 'reason' => 'dipercaya jaga toko', 'device_id' => $this->device->id,
        ]);
    }

    public function test_sensitive_change_without_reason_is_refused(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $cashier = User::factory()->role(Role::Cashier)->create();

        $this->withToken($token)->patchJson("/api/users/{$cashier->id}", ['role' => 'manager'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_owner_cannot_be_demoted_or_deactivated(): void
    {
        [$owner, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->patchJson("/api/users/{$owner->id}", ['role' => 'cashier', 'reason' => 'x'])->assertStatus(422);
        $this->withToken($token)->patchJson("/api/users/{$owner->id}", ['is_active' => false, 'reason' => 'x'])->assertStatus(422);
        $this->assertSame(Role::Owner, $owner->fresh()->role);
    }

    public function test_owner_can_filter_the_log(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        AuditLog::create(['action' => 'a.one']);
        AuditLog::create(['action' => 'b.two']);

        $res = $this->withToken($token)->getJson('/api/audit-logs?action=a.one')->assertOk();

        $this->assertSame(['a.one'], collect($res->json('data'))->pluck('action')->unique()->values()->all());
    }
}
