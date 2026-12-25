<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SessionTimeoutTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_idle_session_past_thirty_minutes_redirects_to_login_and_logs_out(): void
    {
        $this->withoutVite();
        $start = CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta');
        Carbon::setTestNow($start);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->withSession([
                'auth.login_at' => $start->getTimestamp(),
                'auth.last_activity' => $start->getTimestamp(),
            ])
            ->get('/beranda')
            ->assertOk();

        Carbon::setTestNow($start->addMinutes(29));
        $this->get('/beranda')->assertOk();

        Carbon::setTestNow($start->addMinutes(59)->addSeconds(1));
        $this->get('/beranda')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_absolute_session_past_twelve_hours_redirects_even_when_active(): void
    {
        $this->withoutVite();
        $now = CarbonImmutable::parse('2026-12-24 22:00:00', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->withSession([
                'auth.login_at' => $now->subHours(12)->subSecond()->getTimestamp(),
                'auth.last_activity' => $now->subMinute()->getTimestamp(),
            ])
            ->get('/beranda')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_authenticated_session_within_limits_is_allowed_and_activity_is_refreshed(): void
    {
        $this->withoutVite();
        $start = CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta');
        Carbon::setTestNow($start);
        $admin = $this->admin();

        $response = $this->actingAs($admin)
            ->withSession([
                'auth.login_at' => $start->subHours(2)->getTimestamp(),
                'auth.last_activity' => $start->subMinutes(10)->getTimestamp(),
            ])
            ->get('/beranda');

        $response->assertOk();
        $response->assertSessionHas('auth.last_activity', $start->getTimestamp());
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }
}
