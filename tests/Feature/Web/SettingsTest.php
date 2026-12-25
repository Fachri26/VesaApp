<?php

namespace Tests\Feature\Web;

use App\Models\TelegramUser;
use App\Models\User;
use App\Services\Parser\Money\NominalPolicy;
use App\Services\Settings\Settings;
use App\Services\Telegram\UpdateIntake;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dapat_mengubah_ambang_dan_langsung_dipakai_nominal_policy_dengan_audit(): void
    {
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put('/pengaturan/ambang', [
                'confirm_below' => '50000',
                'confirm_above' => '1000000',
                'long_threshold' => '3900',
                'max_questions' => '3',
                'expire_hours' => '12',
            ])
            ->assertRedirect(route('settings.index'));

        $this->assertSame(50000, Settings::get('nominal.confirm_below'));

        $policy = app(NominalPolicy::class);
        $this->assertContains('di_bawah_ambang', $policy->reasonsFor(40000));
        $this->assertNotContains('di_bawah_ambang', $policy->reasonsFor(75000));

        $audits = DB::table('audit_logs')->where('action', 'settings_updated')->get();
        $this->assertCount(1, $audits);

        $audit = $audits->first();
        $this->assertSame('admin@contoh.test', $audit->actor);
        $this->assertSame('setting', $audit->entry_type);
        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['nominal.confirm_below'], array_keys($changes));
        $this->assertSame(100000, $changes['nominal.confirm_below']['from']);
        $this->assertSame(50000, $changes['nominal.confirm_below']['to']);

        config(['services.telegram.bot_token' => 'TOKEN-RAHASIA-UJI-12345']);

        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Settings/Index');
                $props = $page->toArray()['props'];

                $this->assertSame(50000, $props['values']['confirm_below']);
                $this->assertSame(1000000, $props['values']['confirm_above']);
                $this->assertTrue($props['botTokenConfigured']);
                $this->assertCount(9, $props['conflicts']);
                $this->assertSame(
                    ['K1', 'K2', 'K3', 'K4', 'K5', 'K6', 'K7', 'K8', 'K9'],
                    array_column($props['conflicts'], 'key'),
                );
                $this->assertSame('A', $props['conflicts'][0]['value']);
                $this->assertStringNotContainsString('TOKEN-RAHASIA-UJI-12345', json_encode($props, JSON_THROW_ON_ERROR));
                $this->assertArrayNotHasKey('bot_token', $props);
            });
    }

    public function test_validasi_ambang_opsi_bentrok_dan_jam_pengingat(): void
    {
        $this->seed(SettingsSeeder::class);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put('/pengaturan/ambang', [
                'confirm_below' => '200000',
                'confirm_above' => '100000',
                'long_threshold' => '3900',
                'max_questions' => '3',
                'expire_hours' => '12',
            ])
            ->assertSessionHasErrors('confirm_below');

        $this->assertSame(100000, Settings::get('nominal.confirm_below'));
        $this->assertSame(1000000, Settings::get('nominal.confirm_above'));

        $this->actingAs($admin)
            ->put('/pengaturan/ambang', [
                'confirm_below' => '50000',
                'confirm_above' => '1000000',
                'long_threshold' => '499',
                'max_questions' => '4',
                'expire_hours' => '73',
            ])
            ->assertSessionHasErrors(['long_threshold', 'max_questions', 'expire_hours']);

        $this->actingAs($admin)
            ->put('/pengaturan/bentrok', [
                'options' => [
                    'K1' => 'B',
                    'K2' => 'D',
                    'K3' => 'A',
                    'K4' => 'A',
                    'K5' => 'A',
                    'K6' => 'A',
                    'K7' => 'A',
                    'K8' => 'A',
                    'K9' => 'A',
                    'K10' => 'A',
                    'K12' => 'A',
                ],
            ])
            ->assertSessionHasErrors(['options.K10', 'options.K12']);

        $this->assertSame('A', Settings::get('conflict.K1'));
        $this->assertSame(0, DB::table('audit_logs')->count());

        $this->actingAs($admin)
            ->put('/pengaturan/bentrok', ['options' => ['K2' => 'E']])
            ->assertSessionHasErrors('options.K2');

        $this->actingAs($admin)
            ->put('/pengaturan/bentrok', ['options' => ['K2' => 'D']])
            ->assertRedirect(route('settings.index'));

        $this->assertSame('D', Settings::get('conflict.K2'));
        $this->assertSame('A', Settings::get('conflict.K1'));

        $this->actingAs($admin)
            ->put('/pengaturan/pengingat', [
                'morning_time' => '25:00',
                'morning_enabled' => true,
                'morning_empty_message' => false,
                'catchup_window_hours' => 3,
            ])
            ->assertSessionHasErrors('morning_time');

        $this->assertSame('07:00', Settings::get('reminder.morning_time'));

        $this->actingAs($admin)
            ->put('/pengaturan/pengingat', [
                'morning_time' => '06:30',
                'morning_enabled' => false,
                'morning_empty_message' => true,
                'catchup_window_hours' => 13,
            ])
            ->assertSessionHasErrors('catchup_window_hours');

        $this->actingAs($admin)
            ->put('/pengaturan/pengingat', [
                'morning_time' => '06:30',
                'morning_enabled' => false,
                'morning_empty_message' => true,
                'catchup_window_hours' => 2,
            ])
            ->assertRedirect(route('settings.index'));

        $this->assertSame('06:30', Settings::get('reminder.morning_time'));
        $this->assertFalse(Settings::get('reminder.morning_enabled'));
        $this->assertTrue(Settings::get('reminder.morning_empty_message'));
        $this->assertSame(2, Settings::get('reminder.catchup_window_hours'));

        $audit = DB::table('audit_logs')
            ->where('action', 'settings_updated')
            ->orderByDesc('id')
            ->first();
        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('07:00', $changes['reminder.morning_time']['from']);
        $this->assertSame('06:30', $changes['reminder.morning_time']['to']);
        $this->assertTrue($changes['reminder.morning_enabled']['from']);
        $this->assertFalse($changes['reminder.morning_enabled']['to']);
    }

    public function test_telegram_user_ditambah_dicabut_dan_update_dicabut_tidak_masuk_pesan_masuk(): void
    {
        $this->seed(SettingsSeeder::class);
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => 'abc', 'chat_name' => 'X'])
            ->assertSessionHasErrors('telegram_id');

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => '99999999999999999999', 'chat_name' => 'X'])
            ->assertSessionHasErrors('telegram_id');

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => '0', 'chat_name' => 'X'])
            ->assertSessionHasErrors('telegram_id');

        $this->assertDatabaseCount('telegram_users', 0);

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => '900001', 'chat_name' => ' Teknisi Uji '])
            ->assertRedirect(route('settings.index'));

        $user = TelegramUser::query()->findOrFail(900001);
        $this->assertSame('Teknisi Uji', $user->chat_name);
        $this->assertNull($user->revoked_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'telegram_user_added',
            'entry_type' => 'telegram_user',
            'entry_id' => 900001,
            'actor' => 'admin@contoh.test',
        ]);

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => '900001'])
            ->assertSessionHasErrors('telegram_id');

        $intake = app(UpdateIntake::class);
        $first = $intake->handle($this->textUpdate(7001, 900001, 'Halo'));
        $this->assertNotNull($first);
        $this->assertDatabaseCount('pesan_masuk', 1);

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'revoke', 'telegram_id' => '900001'])
            ->assertRedirect(route('settings.index'));

        $user->refresh();
        $this->assertNotNull($user->revoked_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'telegram_user_revoked',
            'entry_type' => 'telegram_user',
            'entry_id' => 900001,
        ]);

        $second = $intake->handle($this->textUpdate(7002, 900001, 'Halo lagi'));
        $this->assertNull($second);
        $this->assertDatabaseCount('pesan_masuk', 1);

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'revoke', 'telegram_id' => '123456'])
            ->assertSessionHasErrors('telegram_id');

        $this->actingAs($admin)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => '900001', 'chat_name' => 'Teknisi Kembali'])
            ->assertRedirect(route('settings.index'));

        $user->refresh();
        $this->assertNull($user->revoked_at);
        $this->assertSame('Teknisi Kembali', $user->chat_name);

        config(['services.telegram.developer_ids' => ['900001']]);
        $this->app['env'] = 'production';

        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Settings/Index');
                $props = $page->toArray()['props'];

                $this->assertNotEmpty($props['warnings']);
                $this->assertStringContainsString('pengembang', $props['warnings'][0]);
                $this->assertSame(900001, $props['telegramUsers'][0]['telegram_id']);
                $this->assertSame('aktif', $props['telegramUsers'][0]['status']);
            });
    }

    public function test_nama_teknisi_disimpan_dinormalisasi_dan_audit(): void
    {
        $this->seed(SettingsSeeder::class);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put('/pengaturan/parser', ['technician_names' => "Andi\n  Budi  \n\nandi\n"])
            ->assertRedirect(route('settings.index'));

        $this->assertSame(['Andi', 'Budi'], Settings::get('parser.technician_names'));

        $audit = DB::table('audit_logs')->where('action', 'settings_updated')->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], $changes['parser.technician_names']['from']);
        $this->assertSame(['Andi', 'Budi'], $changes['parser.technician_names']['to']);

        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame(['Andi', 'Budi'], $props['values']['technician_names']);
            });

        $this->actingAs($admin)
            ->put('/pengaturan/parser', ['technician_names' => [str_repeat('a', 101)]])
            ->assertSessionHasErrors('technician_names.0');

        $this->assertSame(['Andi', 'Budi'], Settings::get('parser.technician_names'));
    }

    public function test_non_admin_dan_tamu_tidak_dapat_mengakses_pengaturan(): void
    {
        $this->seed(SettingsSeeder::class);
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);

        $this->actingAs($developer)->get('/pengaturan')->assertForbidden();
        $this->actingAs($developer)
            ->put('/pengaturan/ambang', [
                'confirm_below' => '50000',
                'confirm_above' => '1000000',
                'long_threshold' => '3900',
                'max_questions' => '3',
                'expire_hours' => '12',
            ])
            ->assertForbidden();
        $this->actingAs($developer)
            ->put('/pengaturan/telegram', ['action' => 'add', 'telegram_id' => '900001'])
            ->assertForbidden();
        $this->actingAs($developer)
            ->put('/pengaturan/bentrok', ['options' => ['K1' => 'B']])
            ->assertForbidden();
        $this->actingAs($developer)
            ->put('/pengaturan/pengingat', [
                'morning_time' => '07:00',
                'morning_enabled' => true,
                'morning_empty_message' => false,
                'catchup_window_hours' => 3,
            ])
            ->assertForbidden();
        $this->actingAs($developer)
            ->put('/pengaturan/parser', ['technician_names' => 'Andi'])
            ->assertForbidden();

        auth()->logout();

        $this->get('/pengaturan')->assertRedirect(route('login'));
        $this->put('/pengaturan/ambang', [])->assertRedirect(route('login'));
    }

    /**
     * @return array<string, mixed>
     */
    private function textUpdate(int $updateId, int $telegramId, string $text): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'Pengirim'],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => $text,
            ],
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
