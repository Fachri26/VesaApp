<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    public function test_admin_response_contains_security_headers_and_no_hsts_over_http(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get('/beranda');

        $response->assertOk();
        $response->assertHeader('Content-Security-Policy', self::CSP);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_header_is_sent_only_on_https_requests(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get('https://localhost/beranda');

        $response->assertOk();
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_login_page_also_receives_baseline_security_headers(): void
    {
        $this->withoutVite();

        $response = $this->get('/login');

        $response->assertOk();
        $response->assertHeader('Content-Security-Policy', self::CSP);
        $response->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_production_error_page_does_not_leak_stack_trace_when_debug_disabled(): void
    {
        config(['app.debug' => false]);

        Route::middleware('web')->get('/uji-galat-server', function (): never {
            throw new RuntimeException('pesan-rahasia-stack-trace');
        });

        $response = $this->get('/uji-galat-server');

        $response->assertStatus(500);
        $response->assertDontSee('pesan-rahasia-stack-trace');
        $response->assertDontSee('RuntimeException');
        $response->assertDontSee('uji-galat-server');
    }

    public function test_shared_props_only_contain_whitelisted_auth_user_keys(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get('/beranda');
        $response->assertOk();

        $response->assertInertia(function ($page) {
            $page->component('Beranda')
                ->where('auth.user.id', $this->admin()->id)
                ->where('auth.user.email', 'admin@contoh.test')
                ->where('auth.user.role', 'admin')
                ->missing('auth.user.password')
                ->missing('auth.user.remember_token');

            $props = $page->toArray()['props'];
            $this->assertSame([
                'errors',
                'auth',
                'nav',
                'bot',
                'today',
                'schedules',
                'pending',
                'overdue',
                'overdue_summary',
                'supplier_debt',
            ], array_keys($props));
            $this->assertSame(['id', 'name', 'email', 'role'], array_keys($props['auth']['user']));
            $this->assertSame(['reviewCount', 'todayScheduleCount'], array_keys($props['nav']));
            $this->assertSame(['health'], array_keys($props['bot']));
            $this->assertSame(['warning'], array_keys($props['bot']['health']));
        });

        $html = $response->getContent();
        foreach (['password', 'remember_token', 'api_key', 'snapshots', 'raw_text', 'masked_text'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $html);
        }
    }

    public function test_expensive_endpoint_limiters_return_429_with_retry_after(): void
    {
        $admin = $this->admin();

        Route::middleware(['web', 'auth', 'admin', 'throttle:finalize'])->get('/uji-finalize', fn () => 'ok');
        Route::middleware(['web', 'auth', 'admin', 'throttle:export'])->get('/uji-export', fn () => 'ok');
        Route::middleware(['web', 'auth', 'admin', 'throttle:replay'])->get('/uji-replay', fn () => 'ok');

        foreach (['/uji-finalize' => 10, '/uji-export' => 5, '/uji-replay' => 10] as $path => $limit) {
            for ($attempt = 1; $attempt <= $limit; $attempt++) {
                $this->actingAs($admin)->get($path)->assertOk();
            }

            $this->actingAs($admin)
                ->get($path)
                ->assertStatus(429)
                ->assertHeader('Retry-After');
        }
    }

    private function admin(): User
    {
        return User::query()->firstOrCreate(
            ['email' => 'admin@contoh.test'],
            ['name' => 'Admin Uji', 'role' => 'admin'],
        );
    }
}
