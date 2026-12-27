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
        $this->todaySchedule();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, DB::table('outbound_messages')->count());

        $log = DB::table('pengingat_log')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNotNull($log->skipped_at);
    }

    public function test_pengingat_30_menit_susulan_30_belum_teruji_sampai_t057(): void
    {
        $this->markTestIncomplete(
            'Pengingat 30 menit (susulan_30) belum ada karena T-057; skenario (l) untuk eksekusi ganda menit sama, jendela susul 30 menit/lebih dari 3 jam, dan jadwal tentatif tanpa baris susulan_30 belum dapat diuji.',
        );
    }

    private function todaySchedule(): Schedule
    {
        $client = Client::query()->where('name', 'Bu Contoh')->firstOrFail();

        return Schedule::query()->create([
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'starts_at' => $this->wib('2026-12-27 08:00:00')->utc(),
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati No. 7',
            'status' => 'terjadwal',
            'version' => 1,
            'reminder_enabled' => true,
        ]);
    }
}
