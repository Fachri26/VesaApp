<?php

namespace Tests\Feature\Messaging;

use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelegramUsersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_add_creates_row_and_remove_revokes_without_deleting(): void
    {
        $this->artisan('telegram:users:add', [
            'telegram_id' => '555001',
            '--name' => 'Teknisi Uji',
        ])->assertSuccessful();

        $user = TelegramUser::query()->findOrFail(555001);
        $this->assertSame('Teknisi Uji', $user->chat_name);
        $this->assertNull($user->revoked_at);

        $this->artisan('telegram:users:remove', ['telegram_id' => '555001'])->assertSuccessful();

        $user->refresh();
        $this->assertNotNull($user->revoked_at);
        $this->assertDatabaseHas('telegram_users', ['telegram_id' => 555001]);

        $this->artisan('telegram:users:add', ['telegram_id' => '555001'])->assertSuccessful();

        $user->refresh();
        $this->assertNull($user->revoked_at);
        $this->assertSame('Teknisi Uji', $user->chat_name);
    }

    public function test_remove_rejects_unknown_user(): void
    {
        $this->artisan('telegram:users:remove', ['telegram_id' => '999999'])
            ->assertFailed()
            ->expectsOutputToContain('tidak ditemukan');

        $this->assertDatabaseCount('telegram_users', 0);
    }

    public function test_commands_reject_non_numeric_ids(): void
    {
        $this->artisan('telegram:users:add', ['telegram_id' => 'bukan-angka'])->assertFailed();
        $this->artisan('telegram:users:remove', ['telegram_id' => '0'])->assertFailed();

        $this->assertDatabaseCount('telegram_users', 0);
    }

    public function test_add_without_name_keeps_existing_chat_name(): void
    {
        $this->artisan('telegram:users:add', ['telegram_id' => '555002', '--name' => 'Nama Awal'])->assertSuccessful();
        $this->artisan('telegram:users:add', ['telegram_id' => '555002'])->assertSuccessful();

        $this->assertSame('Nama Awal', TelegramUser::query()->findOrFail(555002)->chat_name);
    }
}
