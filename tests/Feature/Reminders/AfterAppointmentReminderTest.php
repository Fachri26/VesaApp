<?php

namespace Tests\Feature\Reminders;

use App\Models\Client;
use App\Models\OutboundMessage;
use App\Models\ReminderLog;
use App\Models\Schedule;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Reminders\AfterAppointmentReminderDispatcher;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeChannel;
use Tests\TestCase;

class AfterAppointmentReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET LOCAL TIME ZONE 'UTC'");
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_jam_beku_10_00_jadwal_09_30_mengirim_tepat_satu_pesan_dan_satu_baris_log(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $schedule = $this->schedule($client, [
            'code' => 'J-10',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
            'reminder_enabled' => true,
        ]);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();
        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $message = $channel->calls[0]['message'];
        $this->assertSame(1001, $message->chatId);
        $this->assertStringContainsString('Sudah lewat 30 menit sejak jadwal', (string) $message->text);
        $this->assertStringContainsString('09.30 WIB', (string) $message->text);
        $this->assertStringContainsString('Bu Sari', (string) $message->text);
        $this->assertStringContainsString('(J-10)', (string) $message->text);
        $this->assertCount(1, $message->buttons);
        $this->assertCount(3, $message->buttons[0]);
        $this->assertSame(['Sudah', 'Akan ke sana', 'Batal'], array_map(
            static fn ($button): string => $button->text,
            $message->buttons[0],
        ));
        $this->assertSame(
            ["r30:{$schedule->id}:sudah", "r30:{$schedule->id}:jalan", "r30:{$schedule->id}:batal"],
            array_map(static fn ($button): string => $button->callbackData, $message->buttons[0]),
        );

        $logs = ReminderLog::query()->where('kind', 'susulan_30')->get();
        $this->assertCount(1, $logs);
        $log = $logs->first();
        $this->assertSame((int) $schedule->id, $log->schedule_id);
        $this->assertSame('susulan_30', $log->kind);
        $this->assertSame('2026-12-27', $log->date->toDateString());
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNull($log->skipped_at);
        $this->assertSame(1, OutboundMessage::query()->where('kind', 'tombol')->count());
    }

    public function test_jadwal_tidak_layak_tidak_dikirim_dan_tidak_dicatat(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);

        $this->schedule($client, [
            'code' => 'J-11',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => false,
            'status' => 'tentatif',
        ]);
        $this->schedule($client, [
            'code' => 'J-12',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
            'reminder_enabled' => false,
        ]);
        $this->schedule($client, [
            'code' => 'J-13',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'menunggu_konfirmasi',
        ]);
        $deleted = $this->schedule($client, [
            'code' => 'J-14',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $deleted->delete();
        $channel = $this->bindFakeChannel();

        $summary = app(AfterAppointmentReminderDispatcher::class)->dispatchDue();

        $this->assertSame(0, $summary->total());
        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, ReminderLog::query()->where('kind', 'susulan_30')->count());
    }

    public function test_jendela_susul_tepat_3_jam_dicatat_skipped_dan_lebih_dari_3_jam_juga_skipped(): void
    {
        $this->freezeAt('2026-12-27 13:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $boundary = $this->schedule($client, [
            'code' => 'J-15',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $late = $this->schedule($client, [
            'code' => 'J-16',
            'starts_at' => $this->wib('2026-12-27 08:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        $summary = app(AfterAppointmentReminderDispatcher::class)->dispatchDue();

        $this->assertSame(0, $summary->sent);
        $this->assertSame(2, $summary->skipped);
        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, OutboundMessage::query()->count());
        $this->assertSame(2, ReminderLog::query()->where('kind', 'susulan_30')->count());

        foreach ([$boundary, $late] as $schedule) {
            $log = ReminderLog::query()
                ->where('schedule_id', $schedule->id)
                ->where('kind', 'susulan_30')
                ->firstOrFail();
            $this->assertNull($log->sent_at);
            $this->assertNull($log->failed_at);
            $this->assertNotNull($log->skipped_at);
        }
    }

    public function test_dalam_jendela_susul_masih_mengirim_dan_memakai_tanggal_wib_starts_at(): void
    {
        $this->freezeAt('2026-12-27 12:45:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $schedule = $this->schedule($client, [
            'code' => 'J-17',
            'starts_at' => $this->wib('2026-12-27 10:00:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        app(AfterAppointmentReminderDispatcher::class)->dispatchDue();

        $this->assertCount(1, $channel->calls);
        $log = ReminderLog::query()->where('schedule_id', $schedule->id)->firstOrFail();
        $this->assertSame('2026-12-27', $log->date->toDateString());
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->skipped_at);
    }

    public function test_jadwal_23_45_wib_tanggal_log_memakai_hari_starts_at_dan_dikirim_sekali(): void
    {
        $this->freezeAt('2026-12-28 00:15:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $schedule = $this->schedule($client, [
            'code' => 'J-18',
            'starts_at' => $this->wib('2026-12-27 23:45:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();
        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $log = ReminderLog::query()->where('schedule_id', $schedule->id)->firstOrFail();
        $this->assertSame('2026-12-27', $log->date->toDateString());
        $this->assertSame(1, ReminderLog::query()->where('kind', 'susulan_30')->count());
    }

    public function test_jadwal_selesai_sebelum_due_tidak_diingatkan(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $this->schedule($client, [
            'code' => 'J-19',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'selesai',
        ]);
        $channel = $this->bindFakeChannel();

        app(AfterAppointmentReminderDispatcher::class)->dispatchDue();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, ReminderLog::query()->where('kind', 'susulan_30')->count());
    }

    public function test_semua_penerima_aktif_menerima_dan_akun_dicabut_tidak(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $this->activeTelegramUser(1001);
        $this->activeTelegramUser(1002);
        TelegramUser::query()->create([
            'telegram_id' => 1003,
            'chat_name' => 'Dicabut',
            'started_at' => now('UTC'),
            'revoked_at' => now('UTC'),
        ]);
        TelegramUser::query()->create([
            'telegram_id' => 1004,
            'chat_name' => 'Belum start',
            'started_at' => null,
            'revoked_at' => null,
        ]);
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $this->schedule($client, [
            'code' => 'J-20',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        app(AfterAppointmentReminderDispatcher::class)->dispatchDue();

        $this->assertCount(2, $channel->calls);
        $this->assertSame([1001, 1002], array_map(
            static fn (array $call): int => $call['message']->chatId,
            $channel->calls,
        ));
        $this->assertSame(1, ReminderLog::query()->where('kind', 'susulan_30')->count());
    }

    public function test_tanpa_penerima_aktif_baris_klaim_langsung_failed_dan_banner_tampil(): void
    {
        $this->withoutVite();
        $this->freezeAt('2026-12-27 10:00:00');
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $schedule = $this->schedule($client, [
            'code' => 'J-21',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        app(AfterAppointmentReminderDispatcher::class)->dispatchDue();

        $this->assertCount(0, $channel->calls);
        $log = ReminderLog::query()->where('schedule_id', $schedule->id)->firstOrFail();
        $this->assertNull($log->sent_at);
        $this->assertNotNull($log->failed_at);

        $admin = User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->get('/beranda')
            ->assertOk()
            ->assertInertia(function ($page) {
                $warning = $page->toArray()['props']['bot']['health']['warning'];
                $this->assertIsString($warning);
            });
    }

    public function test_telegram_403_mengisi_failed_at_tidak_kirim_ulang_dan_banner_tampil(): void
    {
        $this->withoutVite();
        $this->freezeAt('2026-12-27 10:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $schedule = $this->schedule($client, [
            'code' => 'J-22',
            'starts_at' => $this->wib('2026-12-27 09:30:00'),
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();
        $channel->failWith[] = new BotBlockedException;

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $log = ReminderLog::query()->where('schedule_id', $schedule->id)->firstOrFail();
        $this->assertNull($log->sent_at);
        $this->assertNotNull($log->failed_at);
        $this->assertSame('gagal', OutboundMessage::query()->where('kind', 'tombol')->firstOrFail()->status->value);
        $this->assertCount(1, $channel->calls);

        $this->freezeAt('2026-12-27 10:01:00');
        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $this->assertSame(1, ReminderLog::query()->where('schedule_id', $schedule->id)->count());
        $this->assertSame(1, OutboundMessage::query()->where('kind', 'tombol')->count());

        $admin = User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->get('/beranda')
            ->assertOk()
            ->assertInertia(function ($page) {
                $warning = $page->toArray()['props']['bot']['health']['warning'];
                $this->assertIsString($warning);
                $this->assertStringContainsString('gagal terkirim', $warning);
            });
    }

    private function freezeAt(string $wib): void
    {
        Carbon::setTestNow(Wib::parse($wib));
        CarbonImmutable::setTestNow(Wib::parse($wib));
    }

    private function wib(string $value): CarbonImmutable
    {
        return Wib::parse($value);
    }

    private function activeTelegramUser(int $telegramId = 1001): TelegramUser
    {
        return TelegramUser::query()->create([
            'telegram_id' => $telegramId,
            'chat_name' => 'Teknisi',
            'started_at' => now('UTC'),
            'revoked_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function schedule(Client $client, array $attributes): Schedule
    {
        if (isset($attributes['starts_at']) && $attributes['starts_at'] instanceof \DateTimeInterface) {
            $attributes['starts_at'] = Wib::toUtc($attributes['starts_at']);
        }

        return Schedule::factory()->create(array_merge([
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati 1',
            'status' => 'terjadwal',
            'reminder_enabled' => true,
        ], $attributes));
    }

    private function bindFakeChannel(): FakeChannel
    {
        $channel = new FakeChannel;
        $this->app->instance(ChannelInterface::class, $channel);

        return $channel;
    }
}
