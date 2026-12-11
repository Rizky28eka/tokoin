<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\File;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    public function test_every_api_answer_carries_the_security_headers(): void
    {
        $this->registerDevice();

        foreach ([$this->getJson('/api/me'), $this->postJson('/api/login', []), $this->getJson('/api/tidak-ada')] as $res) {
            $res->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        }
    }

    public function test_hsts_only_over_https(): void
    {
        $this->getJson('/api/me')->assertHeaderMissing('Strict-Transport-Security');
        $this->getJson('https://localhost/api/me')->assertHeader('Strict-Transport-Security');
    }

    public function test_answers_for_signed_in_users_are_never_cached(): void
    {
        [, $token] = $this->signIn(Role::Cashier);

        $this->withToken($token)->getJson('/api/settings')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_cors_allows_no_foreign_origin_by_default(): void
    {
        $this->registerDevice();

        $res = $this->withHeaders(['Origin' => 'https://jahat.example', 'Access-Control-Request-Method' => 'POST'])->call('OPTIONS', '/api/login');
        $this->assertNull($res->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame([], config('cors.allowed_origins'));
        $this->assertFalse(config('cors.supports_credentials'));
    }

    public function test_cors_allows_only_the_listed_origin_and_headers(): void
    {
        config(['cors.allowed_origins' => ['https://toko.example']]);
        $this->app->forgetInstance(HandleCors::class);

        $ok = $this->withHeaders(['Origin' => 'https://toko.example', 'Access-Control-Request-Method' => 'POST', 'Access-Control-Request-Headers' => 'authorization,x-device-key'])
            ->call('OPTIONS', '/api/login');
        $this->assertSame('https://toko.example', $ok->headers->get('Access-Control-Allow-Origin'));

        // asal lain tidak pernah dicerminkan kembali; peramban menolak karena nilainya bukan asalnya sendiri
        $other = $this->withHeaders(['Origin' => 'https://jahat.example', 'Access-Control-Request-Method' => 'POST'])->call('OPTIONS', '/api/login');
        $this->assertNotSame('https://jahat.example', $other->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $other->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_pins_and_tokens_are_never_flashed_or_written_to_the_audit_log_or_log_file(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        $flash = (new \ReflectionProperty($handler, 'dontFlash'))->getValue($handler);
        foreach (['pin', 'credit_approval_token', 'approval_token'] as $field) {
            $this->assertContains($field, $flash);
        }

        $log = storage_path('logs/laravel.log');
        File::delete($log);
        [$cashier, $token] = $this->signIn(Role::Cashier);
        User::factory()->role(Role::Manager)->create(['username' => 'mgr', 'pin' => '482915']);

        $this->postJson('/api/login', ['username' => 'cashier-user', 'pin' => '764312'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/approvals', ['username' => 'mgr', 'pin' => '764312', 'purpose' => 'void', 'reason' => 'salah ketik']);
        $this->withToken($token)->postJson('/api/approvals', ['username' => 'mgr', 'pin' => '482915', 'purpose' => 'void', 'reason' => 'salah ketik']);

        $audit = json_encode(AuditLog::all()->toArray());
        $haystack = $audit.(File::exists($log) ? File::get($log) : '');
        foreach (['764312', '482915'] as $pin) {
            $this->assertStringNotContainsString($pin, $haystack);
        }
    }

    public function test_forwarded_https_is_trusted_only_from_a_listed_proxy(): void
    {
        $forwarded = ['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'];

        // tanpa daftar proxy: header palsu dari klien mana pun diabaikan
        $this->withServerVariables($forwarded)->getJson('/api/me')->assertHeaderMissing('Strict-Transport-Security');

        config(['app.trusted_proxies' => ['127.0.0.1']]);
        (new AppServiceProvider($this->app))->boot();
        try {
            $this->withServerVariables($forwarded)->getJson('/api/me')->assertHeader('Strict-Transport-Security');
        } finally {
            TrustProxies::flushState();
        }
    }
}
