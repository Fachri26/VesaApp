<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Policies\BasePolicy;
use App\Support\AdminAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_base_policy_denies_everything_by_default_and_helper_allows_admin(): void
    {
        $admin = $this->user('admin');
        $developer = $this->user('developer');
        $policy = new class extends BasePolicy
        {
            public function probe(User $user): Response
            {
                return $this->allowAdmin($user);
            }
        };

        $this->assertTrue($policy->viewAny($admin)->denied());
        $this->assertTrue($policy->update($admin, new \stdClass)->denied());
        $this->assertTrue($policy->delete($admin, new \stdClass)->denied());
        $this->assertTrue($policy->probe($admin)->allowed());
        $this->assertTrue($policy->probe($developer)->denied());
    }

    public function test_developer_role_is_never_allowed_in_production_even_with_flag(): void
    {
        config(['auth.admin.developer_allowed_in_testing' => true]);
        $developer = $this->user('developer');
        $access = app(AdminAccess::class);

        $this->assertTrue($access->allows($developer));

        $original = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->assertFalse($access->allows($developer));
            $this->assertNotContains('developer', $access->allowedRoles());
            $this->assertContains('admin', $access->allowedRoles());
        } finally {
            $this->app['env'] = $original;
        }
    }

    private function user(string $role): User
    {
        return User::query()->create([
            'name' => 'Pengguna Uji',
            'email' => $role.'@contoh.test',
            'role' => $role,
        ]);
    }
}
