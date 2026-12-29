<?php

namespace Tests\Feature\Web;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\User;
use App\Support\Wib;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SharedPropsTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_props_only_expose_whitelisted_keys(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get('/beranda');
        $response->assertOk();

        $response->assertInertia(function ($page) use ($admin) {
            $page->component('Beranda')
                ->where('auth.user.id', $admin->id)
                ->where('auth.user.name', 'Admin Uji')
                ->where('auth.user.email', 'admin@contoh.test')
                ->where('auth.user.role', 'admin')
                ->where('nav.reviewCount', 0)
                ->where('nav.todayScheduleCount', 0);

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
            $this->assertSame(['user'], array_keys($props['auth']));
            $this->assertSame(['id', 'name', 'email', 'role'], array_keys($props['auth']['user']));
            $this->assertSame(['reviewCount', 'todayScheduleCount'], array_keys($props['nav']));
            $this->assertIsInt($props['nav']['reviewCount']);
            $this->assertSame(0, $props['nav']['reviewCount']);
            $this->assertIsInt($props['nav']['todayScheduleCount']);
            $this->assertSame(0, $props['nav']['todayScheduleCount']);
            $this->assertSame(['health'], array_keys($props['bot']));
            $this->assertSame(['warning'], array_keys($props['bot']['health']));
            $this->assertIsString($props['bot']['health']['warning']);
        });
    }

    public function test_admin_props_and_html_never_contain_forbidden_keys(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get('/beranda');
        $response->assertOk();

        $response->assertInertia(function ($page) {
            $page->component('Beranda');

            $props = $page->toArray()['props'];

            foreach ($this->forbiddenKeys() as $key) {
                $this->assertArrayNotHasKey($key, $props);
                $this->assertArrayNotHasKey($key, $props['auth']);
                $this->assertArrayNotHasKey($key, $props['auth']['user']);
                $this->assertArrayNotHasKey($key, $props['nav']);
                $this->assertArrayNotHasKey($key, $props['bot']);
                $this->assertArrayNotHasKey($key, $props['bot']['health']);
            }
        });

        $html = (string) $response->getContent();
        foreach ($this->forbiddenKeys() as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $html);
        }
    }

    public function test_guest_login_page_receives_whitelisted_shared_props_only(): void
    {
        $this->withoutVite();

        $response = $this->get('/login');
        $response->assertOk();

        $response->assertInertia(function ($page) {
            $page->component('Auth/Login')
                ->where('auth.user', null)
                ->where('nav.reviewCount', 0)
                ->where('nav.todayScheduleCount', 0);

            $props = $page->toArray()['props'];
            $this->assertSame(['errors', 'auth', 'nav'], array_keys($props));
        });
    }

    public function test_today_schedule_count_only_counts_active_schedules_today_wib(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $today = Wib::today();

        Schedule::factory()->create([
            'starts_at' => Wib::toUtc($today->setTime(9, 0)),
            'status' => ScheduleStatus::Terjadwal->value,
        ]);
        Schedule::factory()->create([
            'starts_at' => Wib::toUtc($today->setTime(23, 30)),
            'status' => ScheduleStatus::Selesai->value,
        ]);
        Schedule::factory()->create([
            'starts_at' => Wib::toUtc($today->setTime(11, 0)),
            'status' => ScheduleStatus::Dibatalkan->value,
        ]);
        Schedule::factory()->create([
            'starts_at' => Wib::toUtc($today->addDay()->setTime(0, 30)),
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $this->actingAs($admin)
            ->get('/beranda')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('nav.todayScheduleCount', 2)
                ->where('schedules', fn ($schedules) => count($schedules) === 2));
    }

    /**
     * @return list<string>
     */
    private function forbiddenKeys(): array
    {
        return [
            'password',
            'remember_token',
            'token',
            'secret',
            'api_key',
            'cost',
            'margin',
            'margin_percent',
            'snapshots',
            'raw_text',
            'masked_text',
        ];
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
