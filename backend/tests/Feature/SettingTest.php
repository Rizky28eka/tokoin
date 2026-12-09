<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class SettingTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    public function test_defaults_are_returned_before_anything_is_configured(): void
    {
        [, $token] = $this->signIn(Role::Cashier);

        $this->withToken($token)->getJson('/api/settings')->assertOk()
            ->assertJsonPath('rounding', 0)
            ->assertJsonPath('receipt_width', 58)
            ->assertJsonPath('discount_limit_percent.cashier', 5);
    }

    public function test_owner_changes_settings_and_it_is_audited(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->putJson('/api/settings', [
            'shop_name' => 'Toko Bu Tini', 'rounding' => 100, 'primary_color' => '#0f766e',
            'whatsapp_number' => '6281234567890', 'discount_limit_percent' => ['cashier' => 3, 'manager' => 15],
        ])->assertOk()->assertJsonPath('shop_name', 'Toko Bu Tini')->assertJsonPath('discount_limit_percent.manager', 15);

        $this->withToken($token)->getJson('/api/settings')->assertJsonPath('rounding', 100);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
    }

    public function test_invalid_values_are_rejected(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        foreach ([
            ['rounding' => 250],
            ['primary_color' => 'merah'],
            ['receipt_width' => 40],
            ['whatsapp_number' => '0812345'],
            ['discount_limit_percent' => ['cashier' => 150]],
            ['unknown_key' => 'x', 'discount_limit_percent' => ['hacker' => 1]],
        ] as $bad) {
            $this->withToken($token)->putJson('/api/settings', $bad)->assertStatus(422);
        }
    }

    public function test_qris_is_off_by_default_and_owner_can_configure_it(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->getJson('/api/settings')->assertJsonPath('qris_enabled', false)->assertJsonPath('qris_image_url', null);

        $this->withToken($token)->putJson('/api/settings', ['qris_enabled' => true, 'qris_image_url' => 'https://toko.example/qris.png'])
            ->assertOk()->assertJsonPath('qris_enabled', true)->assertJsonPath('qris_image_url', 'https://toko.example/qris.png');

        $this->withToken($token)->putJson('/api/settings', ['qris_enabled' => 'mungkin'])->assertStatus(422);
        $this->withToken($token)->putJson('/api/settings', ['qris_image_url' => 'bukan-url'])->assertStatus(422);
    }

    public function test_receipt_and_printer_settings(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->getJson('/api/settings')
            ->assertJsonPath('printer_enabled', false)->assertJsonPath('receipt_footer', 'Terima kasih')->assertJsonPath('receipt_header', '');

        $this->withToken($token)->putJson('/api/settings', [
            'receipt_header' => "Jl. Mawar 3\nTelp 0812", 'receipt_footer' => 'Barang tidak dapat ditukar', 'printer_enabled' => true, 'receipt_width' => 80,
        ])->assertOk()->assertJsonPath('printer_enabled', true)->assertJsonPath('receipt_width', 80);

        $this->withToken($token)->putJson('/api/settings', ['receipt_footer' => str_repeat('x', 201)])->assertStatus(422);
        $this->withToken($token)->putJson('/api/settings', ['printer_enabled' => 'ya'])->assertStatus(422);
    }
}
