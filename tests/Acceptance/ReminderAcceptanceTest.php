<?php

namespace Tests\Acceptance;

use App\Models\Client;
use App\Models\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class ReminderAcceptanceTest extends AcceptanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET TIME ZONE 'UTC'");
    }

    public function test_pengingat_pagi_eksekusi_ganda_menit_sama_hanya_satu_pengingat(): void
    {
        $this->freezeWib('2026-12-27 07:00:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->todaySchedule();

        $this->artisan('reminders:dispatch')->assertSuccessful();
        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $this->assertSame(1, DB::table('outbound_messages')->count());

        $logs = DB::table('pengingat_log')->get();
        $this->assertCount(1, $logs);
        $log = $logs->first();
        $this->assertNull($log->schedule_id);
        $this->assertSame('pagi', $log->kind);
        $this->assertSame('2026-12-27', substr((string) $log->date, 0, 10));
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->skipped_at);
    }

    public function test_pengingat_pagi_terlambat_30_menit_tetap_terkirim(): void
    {
        $this->freezeWib('2026-12-27 07:30:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->todaySchedule();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $log = DB::table('pengingat_log')->first();
        $this->assertNotNull($log);
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->skipped_at);
    }

    public function test_pengingat_pagi_terlambat_lebih_dari_3_jam_dilewati(): void
    {
        $this->freezeWib('2026-12-27 10:01:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->todaySchedule('2026-12-27 10:30:00');

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, DB::table('outbound_messages')->count());

        $log = DB::table('pengingat_log')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNotNull($log->skipped_at);
    }

    public function test_pengingat_30_menit_eksekusi_ganda_menit_sama_hanya_satu_pesan_dan_satu_baris(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $schedule = $this->susulanSchedule('2026-12-27 09:30:00');

        $this->artisan('reminders:dispatch')->assertSuccessful();
        $this->artisan('reminders:dispatch')->assertSuccessful();

        $buttonCalls = array_values(array_filter(
            $channel->calls,
            static fn (array $call): bool => $call['kind'] === 'tombol',
        ));
        $this->assertCount(1, $buttonCalls);
        $message = $buttonCalls[0]['message'];
        $this->assertStringContainsString('Sudah lewat 30 menit', (string) $message->text);
        $this->assertCount(3, $message->buttons[0]);

        $logs = DB::table('pengingat_log')->where('kind', 'susulan_30')->get();
        $this->assertCount(1, $logs);
        $log = $logs->first();
        $this->assertSame((int) $schedule->id, (int) $log->schedule_id);
        $this->assertSame('2026-12-27', substr((string) $log->date, 0, 10));
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->skipped_at);
    }

    public function test_pengingat_30_menit_jendela_susul_dan_lewat_3_jam(): void
    {
        $this->freezeWib('2026-12-27 12:45:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->susulanSchedule('2026-12-27 10:00:00');

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $buttonCalls = array_values(array_filter(
            $channel->calls,
            static fn (array $call): bool => $call['kind'] === 'tombol',
        ));
        $this->assertCount(1, $buttonCalls);
        $log = DB::table('pengingat_log')->where('kind', 'susulan_30')->first();
        $this->assertNotNull($log);
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->skipped_at);
    }

    public function test_pengingat_30_menit_lewat_3_jam_mencatat_skipped_tanpa_mengirim(): void
    {
        $this->freezeWib('2026-12-27 13:00:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $schedule = $this->susulanSchedule('2026-12-27 09:30:00');

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $buttonCalls = array_values(array_filter(
            $channel->calls,
            static fn (array $call): bool => $call['kind'] === 'tombol',
        ));
        $this->assertCount(0, $buttonCalls);

        $log = DB::table('pengingat_log')->where('schedule_id', $schedule->id)->where('kind', 'susulan_30')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNotNull($log->skipped_at);
    }

    public function test_pengingat_30_menit_jadwal_tentatif_tidak_dikirim_dan_tidak_dicatat(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $schedule = $this->susulanSchedule('2026-12-27 09:30:00', [
            'time_exact' => false,
            'status' => 'tentatif',
        ]);

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $buttonCalls = array_values(array_filter(
            $channel->calls,
            static fn (array $call): bool => $call['kind'] === 'tombol',
        ));
        $this->assertCount(0, $buttonCalls);
        $this->assertSame(0, DB::table('pengingat_log')->where('schedule_id', $schedule->id)->count());
    }

    private function susulanSchedule(string $startsAtWib, array $overrides = []): Schedule
    {
        $client = Client::query()->where('name', 'Bu Contoh')->firstOrFail();

        return Schedule::query()->create(array_merge([
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'starts_at' => $this->wib($startsAtWib)->utc()->format('Y-m-d H:i:sP'),
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati No. 7',
            'status' => 'terjadwal',
            'version' => 1,
            'reminder_enabled' => true,
        ], $overrides));
    }

    private function todaySchedule(string $startsAtWib = '2026-12-27 08:00:00'): Schedule
    {
        $client = Client::query()->where('name', 'Bu Contoh')->firstOrFail();

        return Schedule::query()->create([
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'starts_at' => $this->wib($startsAtWib)->utc()->format('Y-m-d H:i:sP'),
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati No. 7',
            'status' => 'terjadwal',
            'version' => 1,
            'reminder_enabled' => true,
        ]);
    }
}
