<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_is_available_and_oauth_redirect_uses_google(): void
    {
        $this->withoutVite();
        Socialite::fake('google');

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/Login'));

        $this->get('/auth/google/redirect')
            ->assertRedirect('https://socialite.fake/google/authorize');
    }

    public function test_unregistered_google_account_gets_403_without_session_and_next_request_redirected(): void
    {
        $this->fakeGoogleUser('akun-asing@contoh.test', verified: true);

        $this->get('/auth/google/callback')->assertStatus(403);

        $this->assertGuest();
        $this->assertDatabaseCount('audit_logs', 0);

        $this->get('/beranda')->assertRedirect(route('login'));
    }

    public function test_unverified_google_email_is_rejected_with_403(): void
    {
        $this->admin('admin@contoh.test');
        $this->fakeGoogleUser('admin@contoh.test', verified: false);

        $this->get('/auth/google/callback')->assertStatus(403);
        $this->assertGuest();
    }

    public function test_registered_admin_is_logged_in_redirected_to_beranda_and_audited(): void
    {
        $this->withoutVite();
        $admin = $this->admin('admin@contoh.test');
        $this->fakeGoogleUser('ADMIN@Contoh.Test', verified: true);

        $this->get('/auth/google/callback')->assertRedirect(route('beranda'));

        $this->assertAuthenticatedAs($admin);
        $audit = DB::table('audit_logs')->where('action', 'login')->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);

        $this->get('/beranda')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Beranda'));
    }

    public function test_logout_invalidates_session_and_protected_routes_redirect_to_login(): void
    {
        $admin = $this->admin('admin@contoh.test');

        $this->actingAs($admin)
            ->post('/logout')
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get('/beranda')->assertRedirect(route('login'));
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_callback_rate_limit_returns_429_on_eleventh_request_per_minute(): void
    {
        $this->fakeGoogleUser('akun-asing@contoh.test', verified: true);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->get('/auth/google/callback')->assertStatus(403);
        }

        $this->get('/auth/google/callback')
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_no_registration_or_password_routes_exist(): void
    {
        foreach (['/register', '/forgot-password', '/reset-password'] as $path) {
            $this->get($path)->assertNotFound();
            $this->post($path)->assertNotFound();
        }

        $names = collect(Route::getRoutes()->getRoutes())->map->getName()->filter()->values()->all();
        $this->assertNotContains('register', $names);
        $this->assertNotContains('password.request', $names);
        $this->assertNotContains('password.email', $names);
        $this->assertNotContains('password.reset', $names);
    }

    public function test_developer_cannot_access_admin_pages_by_default(): void
    {
        $this->withoutVite();
        $developer = $this->admin('developer@contoh.test', 'developer');

        $this->actingAs($developer)->get('/beranda')->assertStatus(403);
    }

    public function test_developer_login_is_denied_by_default_and_allowed_only_with_testing_flag(): void
    {
        $developer = $this->admin('developer@contoh.test', 'developer');
        $this->fakeGoogleUser('developer@contoh.test', verified: true);

        $this->get('/auth/google/callback')->assertStatus(403);
        $this->assertGuest();

        config(['auth.admin.developer_allowed_in_testing' => true]);

        $this->get('/auth/google/callback')->assertRedirect(route('beranda'));
        $this->assertAuthenticatedAs($developer);
    }

    public function test_no_admin_get_route_is_readable_without_authentication(): void
    {
        $this->withoutVite();
        $publicNames = ['login', 'auth.google.redirect', 'auth.google.callback', 'health', 'telegram.webhook'];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $name = $route->getName();
            $uri = $route->uri();

            if ($name === null || in_array($name, $publicNames, true)) {
                continue;
            }

            if (str_starts_with($uri, 'storage/') || str_starts_with($uri, '_') || str_contains($uri, '{')) {
                continue;
            }

            $response = $this->get('/'.ltrim($uri, '/'));
            $this->assertContains(
                $response->getStatusCode(),
                [302, 401, 403],
                "Route {$uri} dapat dibaca tanpa autentikasi.",
            );
        }
    }

    private function admin(string $email, string $role = 'admin'): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => strtolower($email),
            'role' => $role,
        ]);
    }

    private function fakeGoogleUser(string $email, bool $verified): void
    {
        Socialite::fake('google', SocialiteUser::fake([
            'email' => $email,
            'email_verified' => $verified,
        ]));
    }
}
