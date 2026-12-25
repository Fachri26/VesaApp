<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UsersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_add_creates_lowercase_email_with_role(): void
    {
        $this->artisan('users:add', ['email' => 'Admin@Contoh.Test'])
            ->assertSuccessful();

        $user = User::query()->firstOrFail();
        $this->assertSame('admin@contoh.test', $user->email);
        $this->assertSame('admin', $user->role);
    }

    public function test_users_add_supports_developer_role_and_rejects_duplicates_or_invalid_input(): void
    {
        $this->artisan('users:add', ['email' => 'dev@contoh.test', '--role' => 'developer'])
            ->assertSuccessful();
        $this->assertSame('developer', User::query()->where('email', 'dev@contoh.test')->value('role'));

        $this->artisan('users:add', ['email' => 'DEV@contoh.test'])->assertFailed();
        $this->artisan('users:add', ['email' => 'bukan-email'])->assertFailed();
        $this->artisan('users:add', ['email' => 'lain@contoh.test', '--role' => 'superadmin'])->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_users_remove_deletes_registered_account_case_insensitively(): void
    {
        User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'hapus@contoh.test',
            'role' => 'admin',
        ]);

        $this->artisan('users:remove', ['email' => 'HAPUS@contoh.test'])->assertSuccessful();
        $this->assertDatabaseCount('users', 0);

        $this->artisan('users:remove', ['email' => 'hapus@contoh.test'])->assertFailed();
        $this->artisan('users:remove', ['email' => 'bukan-email'])->assertFailed();
    }
}
