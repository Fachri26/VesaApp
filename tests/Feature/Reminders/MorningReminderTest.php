<?php

namespace Tests\Feature\Reminders;

use App\Jobs\SendOutboundMessage;
use App\Models\Client;
use App\Models\OutboundMessage;
use App\Models\ReminderLog;
use App\Models\Schedule;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Messaging\Exceptions\RateLimitedException;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeChannel;
use Tests\TestCase;

class MorningReminderTest extends TestCase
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
        parent::tearDown();
    }

    public function test_jam_beku_07_00_mengirim_tepat_satu_pesan_dan_tidak_mengirim_ulang(): void
    {
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        $clientA = Client::factory()->create(['name' => 'Bu Sari']);
        $clientB = Client::factory()->create(['name' => 'Pak Budi']);
        $clientC = Client::factory()->create(['name' => 'Bu Menunggu']);

        $this->schedule($clientA, [
            'code' => 'J-10',
            'starts_at' => $this->wib('2026-12-27 08:00:00'),
            'time_exact' => true,
            'location' => 'Jl. Melati 1',
            'job_type' => 'laptop_komputer',
            'status' => 'terjadwal',
        ]);
        $this->schedule($clientB, [
            'code' => 'J-11',
            'starts_at' => $this->wib('2026-12-27 10:00:00'),
            'window_end' => $this->wib('2026-12-27 12:00:00'),
            'time_exact' => false,
            'location' => 'Jl. Mawar 2',
            'job_type' => 'cctv',
            'status' => 'tentatif',
        ]);
        $this->schedule($clientC, [
            'code' => 'J-12',
            'starts_at' => $this->wib('2026-12-27 13:00:00'),
            'time_exact' => true,
            'location' => 'Jl. Anggrek 3',
            'job_type' => 'listrik_jaringan',
            'status' => 'menunggu_konfirmasi',
        ]);

        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $message = $channel->calls[0]['message'];
        $this->assertSame(1001, $message->chatId);
        $this->assertStringContainsString('Bu Sari', (string) $message->text);
        $this->assertStringContainsString('J-10', (string) $message->text);
        $this->assertStringContainsString('Jl. Melati 1', (string) $message->text);
        $this->assertStringContainsString('Pak Budi', (string) $message->text);
        $this->assertStringContainsString('J-11', (string) $message->text);
        $this->assertStringContainsString('belum pasti', (string) $message->text);
        $this->assertStringNotContainsString('J-12', (string) $message->text);
        $this->assertStringNotContainsString('Bu Menunggu', (string) $message->text);

        $log = ReminderLog::query()->firstOrFail();
        $this->assertNull($log->schedule_id);
        $this->assertSame('pagi', $log->kind);
        $this->assertSame('2026-12-27', $log->date->toDateString());
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNull($log->skipped_at);

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $this->assertSame(1, OutboundMessage::query()->count());
        $this->assertSame(1, ReminderLog::query()->count());
    }

    public function test_jendela_susul_09_59_masih_mengirim_dan_10_01_dilewati(): void
    {
        $this->freezeAt('2026-12-27 09:59:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $this->schedule($client, [
            'starts_at' => $this->wib('2026-12-27 11:00:00'),
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $log = ReminderLog::query()->firstOrFail();
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->skipped_at);
    }

    public function test_lewat_jendela_susul_10_01_mencatat_skipped_tanpa_mengirim(): void
    {
        $this->freezeAt('2026-12-27 10:01:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $this->schedule($client, [
            'starts_at' => $this->wib('2026-12-27 11:00:00'),
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, OutboundMessage::query()->count());
        $log = ReminderLog::query()->firstOrFail();
        $this->assertSame('2026-12-27', $log->date->toDateString());
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNotNull($log->skipped_at);
    }

    public function test_tanpa_jadwal_dan_pesan_kosong_false_tidak_mengirim_tetapi_baris_klaim_ada(): void
    {
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, OutboundMessage::query()->count());
        $this->assertSame(1, ReminderLog::query()->where('kind', 'pagi')->whereNull('schedule_id')->count());
    }

    public function test_tanpa_jadwal_dan_pesan_kosong_true_mengirim_kalimat_singkat(): void
    {
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        Settings::set('reminder.morning_empty_message', true);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $this->assertSame('Tidak ada jadwal hari ini.', $channel->calls[0]['message']->text);
    }

    public function test_pengingat_global_mati_tidak_ada_klaim_maupun_kirim(): void
    {
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        Settings::set('reminder.morning_enabled', false);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, ReminderLog::query()->count());
        $this->assertSame(0, OutboundMessage::query()->count());
    }

    public function test_pesan_hanya_memuat_status_yang_diizinkan_dan_menandai_selesai(): void
    {
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);

        $this->schedule($client, [
            'code' => 'J-20',
            'starts_at' => $this->wib('2026-12-27 06:30:00'),
            'status' => 'selesai',
        ]);
        foreach (['dibatalkan', 'belum_sepakat'] as $index => $status) {
            $this->schedule($client, [
                'code' => 'J-21'.$index,
                'starts_at' => $this->wib('2026-12-27 09:00:00'),
                'status' => $status,
            ]);
        }
        $deleted = $this->schedule($client, [
            'code' => 'J-22',
            'starts_at' => $this->wib('2026-12-27 10:00:00'),
            'status' => 'terjadwal',
        ]);
        $deleted->delete();

        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $text = (string) $channel->calls[0]['message']->text;
        $this->assertStringContainsString('J-20', $text);
        $this->assertStringContainsString('(selesai)', $text);
        $this->assertStringNotContainsString('J-21', $text);
        $this->assertStringNotContainsString('J-22', $text);
    }

    public function test_gagal_403_mengisi_failed_at_tidak_retry_dan_mengisi_bot_health_warning(): void
    {
        $this->withoutVite();
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $this->schedule($client, [
            'starts_at' => $this->wib('2026-12-27 08:00:00'),
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();
        $channel->failWith[] = new BotBlockedException;

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $log = ReminderLog::query()->firstOrFail();
        $this->assertNull($log->sent_at);
        $this->assertNotNull($log->failed_at);
        $this->assertSame('gagal', OutboundMessage::query()->firstOrFail()->status->value);
        $this->assertCount(1, $channel->calls);

        $this->freezeAt('2026-12-27 07:01:00');
        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $this->assertSame(1, ReminderLog::query()->count());
        $this->assertSame(1, OutboundMessage::query()->count());

        $admin = User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->get('/beranda')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Beranda');
                $warning = $page->toArray()['props']['bot']['health']['warning'];
                $this->assertIsString($warning);
                $this->assertStringContainsString('gagal terkirim', $warning);
            });
    }

    public function test_429_dijadwalkan_ulang_outbox_sesuai_retry_after_tanpa_retry_adapter(): void
    {
        $this->freezeAt('2026-12-27 07:00:00');
        $this->activeTelegramUser();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $this->schedule($client, [
            'starts_at' => $this->wib('2026-12-27 08:00:00'),
            'status' => 'terjadwal',
        ]);
        $channel = $this->bindFakeChannel();
        $channel->failWith[] = new RateLimitedException(45);

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(1, $channel->calls);
        $outbound = OutboundMessage::query()->firstOrFail();
        $this->assertSame('menunggu', $outbound->status->value);
        $this->assertSame('rate_limited', $outbound->last_error);
        $this->assertSame('2026-12-27 00:00:45', $outbound->available_at->format('Y-m-d H:i:s'));

        $log = ReminderLog::query()->firstOrFail();
        $this->assertNull($log->failed_at);

        $this->freezeAt('2026-12-27 07:00:50');
        app()->call([new SendOutboundMessage($outbound->id), 'handle']);

        $this->assertCount(2, $channel->calls);
        $this->assertSame('terkirim', OutboundMessage::query()->firstOrFail()->status->value);
        $log->refresh();
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->failed_at);
    }

    public function test_tanpa_penerima_started_bot_health_warning_terisi(): void
    {
        $this->withoutVite();
        $this->freezeAt('2026-12-27 07:00:00');
        TelegramUser::query()->create([
            'telegram_id' => 1001,
            'chat_name' => 'Teknisi',
            'started_at' => null,
            'revoked_at' => null,
        ]);
        $channel = $this->bindFakeChannel();

        $this->artisan('reminders:dispatch')->assertSuccessful();

        $this->assertCount(0, $channel->calls);
        $this->assertSame(0, ReminderLog::query()->count());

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
                $this->assertStringContainsString('/start', $warning);
            });
    }

    private function freezeAt(string $wib): void
    {
        Carbon::setTestNow(Wib::parse($wib));
    }

    private function wib(string $value): CarbonImmutable
    {
        return Wib::parse($value);
    }

    private function activeTelegramUser(): TelegramUser
    {
        return TelegramUser::query()->create([
            'telegram_id' => 1001,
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
