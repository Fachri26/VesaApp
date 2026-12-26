<?php

namespace Tests\Feature\System;

use App\Services\Settings\Settings;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PDOException;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_all_typed_defaults(): void
    {
        $this->seed(SettingsSeeder::class);

        $expected = [
            'bot.max_questions' => 3,
            'confirm.expire_hours' => 12,
            'message.long_threshold' => 3900,
            'nominal.confirm_below' => 100000,
            'nominal.confirm_above' => 1000000,
            'reminder.morning_time' => '07:00',
            'reminder.morning_enabled' => true,
            'reminder.morning_empty_message' => false,
            'reminder.catchup_window_hours' => 3,
            'invoice.due_days' => 7,
            'parser.technician_names' => [],
            'schedule.duration_default_min' => 60,
            'schedule.windows' => [
                'pagi' => ['07:00', '11:00'],
                'siang' => ['11:00', '15:00'],
                'sore' => ['15:00', '18:00'],
                'malam' => ['18:00', '21:00'],
            ],
            'schedule.visit_hours' => ['07:00', '21:00'],
            'prayer.offsets_min' => [
                'sebelum' => -30,
                'setelah' => 30,
                'habis' => 30,
                'sekitar' => 0,
            ],
        ];

        foreach (range(1, 9) as $number) {
            $expected["conflict.K{$number}"] = 'A';
        }

        $expected['conflict.K11'] = 'A';
        $expected['conflict.criteria.K1'] = ['item_similarity' => 0.8];
        $expected['conflict.criteria.K6'] = ['window_days' => 1];

        $rows = DB::table('settings')->pluck('value', 'key');

        $this->assertCount(count($expected), $rows);

        foreach ($expected as $key => $value) {
            $this->assertTrue($rows->has($key), "Setting {$key} tidak ditemukan.");
            $stored = json_decode($rows->get($key), true, 512, JSON_THROW_ON_ERROR);
            $this->assertEquals($value, $stored, "Nilai setting {$key} tidak sesuai.");
            $this->assertEquals($value, Settings::get($key));
        }
    }

    public function test_get_validates_type_and_rejects_unknown_keys(): void
    {
        $this->seed(SettingsSeeder::class);

        DB::table('settings')->where('key', 'bot.max_questions')->update([
            'value' => json_encode(4),
        ]);

        $this->expectException(InvalidArgumentException::class);
        Settings::get('bot.max_questions');
    }

    public function test_get_rejects_unknown_key_without_silent_default(): void
    {
        $this->seed(SettingsSeeder::class);

        $this->expectException(InvalidArgumentException::class);
        Settings::get('tidak.dikenal');
    }

    public function test_set_rejects_out_of_range_and_unknown_keys(): void
    {
        $this->seed(SettingsSeeder::class);

        try {
            Settings::set('nominal.confirm_below', -1);
            $this->fail('Nilai negatif seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            Settings::set('tidak.dikenal', 1);
            $this->fail('Kunci tak dikenal seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            Settings::set('nominal.confirm_below', 1000.5);
            $this->fail('Float untuk nominal seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(100000, Settings::get('nominal.confirm_below'));
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_valid_set_persists_value_and_writes_admin_audit(): void
    {
        $this->seed(SettingsSeeder::class);

        Settings::set('nominal.confirm_below', 50000);

        $this->assertSame(50000, Settings::get('nominal.confirm_below'));

        $audit = DB::table('audit_logs')->first();

        $this->assertNotNull($audit);
        $this->assertSame('admin', $audit->actor);
        $this->assertSame('settings_updated', $audit->action);

        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertEquals([
            'nominal.confirm_below' => [
                'from' => 100000,
                'to' => 50000,
            ],
        ], $changes);
    }

    public function test_settings_facade_resolves_repository_and_rejects_invalid_time(): void
    {
        $this->seed(SettingsSeeder::class);

        $this->assertInstanceOf(SettingsRepository::class, app(SettingsRepository::class));

        $this->expectException(InvalidArgumentException::class);
        Settings::set('reminder.morning_time', '25:00');
    }

    public function test_audit_logs_is_insert_select_only_for_vesa_app_role(): void
    {
        $marker = 'test.audit_'.bin2hex(random_bytes(6));
        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'],
            $config['database'],
        );

        $migrator = new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $app = new PDO($dsn, 'vesa_app', 'vesa_app_dev', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        try {
            $insert = $app->prepare(
                'INSERT INTO audit_logs (actor, action, changes, created_at) VALUES (?, ?, CAST(? AS jsonb), now())'
            );
            $insert->execute(['tester', $marker, '{}']);

            $select = $app->prepare('SELECT action FROM audit_logs WHERE action = ?');
            $select->execute([$marker]);
            $this->assertSame($marker, $select->fetchColumn());

            try {
                $app->prepare('UPDATE audit_logs SET actor = ? WHERE action = ?')
                    ->execute(['diubah', $marker]);
                $this->fail('vesa_app seharusnya tidak boleh UPDATE audit_logs.');
            } catch (PDOException $exception) {
                $this->assertSame('42501', $exception->getCode());
            }

            try {
                $app->prepare('DELETE FROM audit_logs WHERE action = ?')->execute([$marker]);
                $this->fail('vesa_app seharusnya tidak boleh DELETE audit_logs.');
            } catch (PDOException $exception) {
                $this->assertSame('42501', $exception->getCode());
            }
        } finally {
            $migrator->prepare('DELETE FROM audit_logs WHERE action = ?')->execute([$marker]);
        }
    }
}
