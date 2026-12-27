<?php

namespace Tests\Feature\Replay;

use App\Models\User;
use App\Policies\ReplayPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ReplayPolicyTest extends TestCase
{
    public function test_admin_is_allowed_and_non_admin_is_denied_for_preview_and_apply(): void
    {
        config(['auth.admin.developer_allowed_in_testing' => false]);

        $admin = new User(['name' => 'Admin', 'email' => 'admin@contoh.test', 'role' => 'admin']);
        $developer = new User(['name' => 'Developer', 'email' => 'dev@contoh.test', 'role' => 'developer']);
        $policy = new ReplayPolicy;

        $this->assertTrue($policy->preview($admin)->allowed());
        $this->assertTrue($policy->apply($admin)->allowed());
        $this->assertTrue($policy->preview($developer)->denied());
        $this->assertTrue($policy->apply($developer)->denied());
        $this->assertTrue($policy->viewAny($admin)->denied());

        $this->assertTrue(Gate::forUser($admin)->allows('preview', ReplayPolicy::class));
        $this->assertTrue(Gate::forUser($admin)->allows('apply', ReplayPolicy::class));
        $this->assertFalse(Gate::forUser($developer)->allows('preview', ReplayPolicy::class));
        $this->assertFalse(Gate::forUser($developer)->allows('apply', ReplayPolicy::class));
    }
}
