<?php

namespace Tests\Feature\Web;

use App\Models\User;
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
                ->where('nav.reviewCount', 0);

            $props = $page->toArray()['props'];

            $this->assertSame([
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
            $this->assertSame(['reviewCount'], array_keys($props['nav']));
            $this->assertIsInt($props['nav']['reviewCount']);
            $this->assertSame(0, $props['nav']['reviewCount']);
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
            $page->component('Auth/Login')->where('auth.user', null)->where('nav.reviewCount', 0);

            $props = $page->toArray()['props'];
            $this->assertSame(['auth', 'nav'], array_keys($props));
        });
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
