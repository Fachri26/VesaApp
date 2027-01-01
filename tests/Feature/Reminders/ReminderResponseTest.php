<?php

namespace Tests\Feature\Reminders;

use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\ConfirmationService;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeChannel;
use Tests\TestCase;

class ReminderResponseTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $this->bindFakeChannel();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_sudah_lalu_konfirmasi_menandai_selesai_dengan_versi_dan_audit(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        $this->runCallback("r30:{$schedule->id}:sudah", 600);

        $confirmation = DB::table('pending_confirmations')->first();
        $this->assertNotNull($confirmation);
        $this->assertSame('menunggu', $confirmation->state);
        $payload = json_decode((string) $confirmation->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('reminder_response', $payload['jenis']);
        $this->assertSame((int) $schedule->id, $payload['schedule_id']);
        $this->assertSame('sudah', $payload['aksi']);
        $this->assertSame(1, $payload['version']);
        $this->assertSame(
            CarbonImmutable::parse((string) $confirmation->created_at, 'UTC')->addHours(12)->toDateTimeString(),
            CarbonImmutable::parse((string) $confirmation->expires_at, 'UTC')->toDateTimeString(),
        );

        $question = DB::table('outbound_messages')
            ->where('idempotency_key', "confirm:{$confirmation->id}:question")
            ->first();
        $this->assertNotNull($question);
        $questionPayload = json_decode((string) $question->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame("c:{$confirmation->id}:ya", $questionPayload['buttons'][0][0]['callback_data']);
        $this->assertSame("c:{$confirmation->id}:batal", $questionPayload['buttons'][0][1]['callback_data']);

        $this->assertSame('terjadwal', $schedule->fresh()->status->value);

        $this->runCallback("c:{$confirmation->id}:ya", 601);

        $updated = $schedule->fresh();
        $this->assertSame('selesai', $updated->status->value);
        $this->assertSame('2026-12-27', $updated->completed_on->toDateString());
        $this->assertSame(2, $updated->version);
        $this->assertSame(1, DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('version', 2)
            ->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'reminder_response')
            ->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'status_changed')
            ->count());

        $this->runCallback("c:{$confirmation->id}:ya", 602);

        $this->assertSame(2, $schedule->fresh()->version);
        $this->assertSame(1, DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('version', 2)
            ->count());
        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText(602));
    }

    public function test_sudah_lalu_batal_konfirmasi_tidak_mengubah_jadwal(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        $this->runCallback("r30:{$schedule->id}:sudah", 610);
        $confirmation = DB::table('pending_confirmations')->firstOrFail();

        $this->runCallback("c:{$confirmation->id}:batal", 611);

        $fresh = $schedule->fresh();
        $this->assertSame('terjadwal', $fresh->status->value);
        $this->assertSame(1, $fresh->version);
        $this->assertNull($fresh->completed_on);
        $this->assertSame('ditolak', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertSame(0, DB::table('entry_versions')->count());
    }

    public function test_konfirmasi_kedaluwarsa_tidak_mengubah_jadwal(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        $this->runCallback("r30:{$schedule->id}:sudah", 620);
        $confirmation = DB::table('pending_confirmations')->firstOrFail();

        $this->freezeAt('2026-12-28 00:00:00');
        app(ConfirmationService::class)->expireDue();

        $this->assertSame('kedaluwarsa', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));

        $this->runCallback("c:{$confirmation->id}:ya", 621);

        $fresh = $schedule->fresh();
        $this->assertSame('terjadwal', $fresh->status->value);
        $this->assertSame(1, $fresh->version);
        $this->assertNull($fresh->completed_on);
        $this->assertSame(0, DB::table('entry_versions')->count());
        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText(621));
    }

    public function test_versi_berbeda_ditolak_sebagai_tombol_basi(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        $this->runCallback("r30:{$schedule->id}:sudah", 630);
        $confirmation = DB::table('pending_confirmations')->firstOrFail();

        $schedule->forceFill(['version' => 2])->save();

        $this->runCallback("c:{$confirmation->id}:ya", 631);

        $fresh = $schedule->fresh();
        $this->assertSame('terjadwal', $fresh->status->value);
        $this->assertSame(2, $fresh->version);
        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText(631));
    }

    public function test_akan_ke_sana_membalas_dan_mencatat_audit_tanpa_mengubah_status(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        $this->runCallback("r30:{$schedule->id}:jalan", 640);

        $this->assertSame('Baik, ditunggu.', $this->answerText(640));
        $this->assertSame('terjadwal', $schedule->fresh()->status->value);
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'reminder_response')
            ->count());
    }

    public function test_batal_pada_jadwal_dirujuk_invoice_terkirim_diarahkan_ke_web_tanpa_perubahan(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        DB::table('documents')->insert([
            'type' => 'invoice',
            'number' => 'INV-2026-001',
            'client_id' => $schedule->client_id,
            'contact_id' => null,
            'schedule_id' => $schedule->id,
            'source_quote_id' => null,
            'subject' => 'Servis laptop',
            'job_location' => 'Jl. Melati 1',
            'issued_on' => '2026-12-20',
            'due_on' => '2026-12-27',
            'discount' => 0,
            'tax_percent' => 0,
            'total' => 100000,
            'status' => 'Terkirim',
            'version' => 1,
            'work_completed_on' => '2026-12-20',
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => null,
            'unlocked_at' => null,
            'unlocked_by' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->runCallback("r30:{$schedule->id}:batal", 650);

        $text = (string) $this->answerText(650);
        $this->assertStringContainsString('tidak dapat dibatalkan lewat bot', $text);
        $this->assertStringContainsString('admin di web', $text);
        $this->assertStringContainsString('INV-2026-001', $text);
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $fresh = $schedule->fresh();
        $this->assertSame('terjadwal', $fresh->status->value);
        $this->assertSame(1, $fresh->version);
        $this->assertNull($fresh->deleted_at);
    }

    public function test_batal_tanpa_dokumen_lalu_konfirmasi_membatalkan_jadwal(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule();

        $this->runCallback("r30:{$schedule->id}:batal", 660);
        $confirmation = DB::table('pending_confirmations')->firstOrFail();

        $this->runCallback("c:{$confirmation->id}:ya", 661);

        $fresh = $schedule->fresh();
        $this->assertSame('dibatalkan', $fresh->status->value);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertSame(2, $fresh->version);
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'status_changed')
            ->count());
    }

    public function test_callback_basi_jadwal_selesai_dijawab_tidak_berlaku(): void
    {
        $this->freezeAt('2026-12-27 10:00:00');
        $schedule = $this->schedule(['status' => 'selesai']);

        $this->runCallback("r30:{$schedule->id}:sudah", 670);

        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText(670));
        $this->assertSame(0, DB::table('pending_confirmations')->count());
    }

    private function freezeAt(string $wib): void
    {
        Carbon::setTestNow(Wib::parse($wib));
        CarbonImmutable::setTestNow(Wib::parse($wib));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function schedule(array $overrides = []): Schedule
    {
        $client = Client::factory()->create(['name' => 'Bu Sari']);

        return Schedule::factory()->create(array_merge([
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'starts_at' => Wib::parse('2026-12-27 09:30:00')->utc()->format('Y-m-d H:i:sP'),
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati 1',
            'status' => 'terjadwal',
            'version' => 1,
            'reminder_enabled' => true,
        ], $overrides));
    }

    private function runCallback(string $data, int $messageId, int $telegramId = 1001): IncomingMessage
    {
        $this->sequence++;
        $id = DB::table('pesan_masuk')->insertGetId([
            'update_id' => 990000 + $this->sequence,
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'telegram_id' => $telegramId,
            'chat_id' => $telegramId,
            'message_id' => $messageId,
            'reply_to_message_id' => null,
            'callback_data' => $data,
            'callback_query_id' => 'cbq-'.$messageId,
            'raw_text' => null,
            'content_hash' => null,
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC')->subMinute()->format('Y-m-d H:i:sP'),
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);

        $message = IncomingMessage::query()->findOrFail($id);

        (new ProcessCallbackQuery($message->id))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );

        return $message;
    }

    private function answerText(int $messageId): ?string
    {
        $incomingId = DB::table('pesan_masuk')
            ->where('callback_query_id', 'cbq-'.$messageId)
            ->orderByDesc('id')
            ->value('id');

        if ($incomingId === null) {
            return null;
        }

        $row = DB::table('outbound_messages')
            ->where('idempotency_key', "answer:cb:{$incomingId}")
            ->first();

        if ($row === null) {
            return null;
        }

        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return $payload['text'] ?? null;
    }

    private function bindFakeChannel(): FakeChannel
    {
        $channel = new FakeChannel;
        $this->app->instance(ChannelInterface::class, $channel);

        return $channel;
    }
}
