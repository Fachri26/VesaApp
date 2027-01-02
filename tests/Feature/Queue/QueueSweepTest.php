<?php

namespace Tests\Feature\Queue;

use App\Jobs\ProcessCallbackQuery;
use App\Jobs\ProcessIncomingMessage;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Audit\EntryWriter;
use App\Services\Bot\ScheduleCallbackHandler;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Services\Telegram\Processing\TemporaryProcessingException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class QueueSweepTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sweep_requeues_expired_lease_and_fails_exhausted_rows(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $retry = $this->createMessage(1, 'diproses', 1, Carbon::parse('2026-12-24 09:59:00', 'UTC'));
        $exhausted = $this->createMessage(2, 'diproses', 3, Carbon::parse('2026-12-24 09:59:00', 'UTC'));
        $fresh = $this->createMessage(3, 'diproses', 1, Carbon::parse('2026-12-24 10:05:00', 'UTC'));

        $this->artisan('queue:sweep')->assertSuccessful();

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $retry->id,
            'status' => 'menunggu',
            'lease_until' => null,
        ]);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $exhausted->id,
            'status' => 'gagal',
            'lease_until' => null,
            'last_error' => 'lease_expired',
        ]);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $fresh->id,
            'status' => 'diproses',
        ]);
    }

    public function test_pesan_yang_dijadwalkan_ulang_karena_ai_gagal_sementara_diproses_lagi_setelah_jatuh_tempo(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $this->bindFailingPipeline();

        $message = $this->createMessage(101, 'menunggu', 0, null);
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        $rescheduled = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('menunggu', $rescheduled->status->value);
        $this->assertSame('ai_timeout', $rescheduled->last_error);
        $this->assertSame('2026-12-24 10:00:30', $rescheduled->available_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:31', 'UTC'));
        $this->artisan('queue:sweep')->assertSuccessful();

        Queue::assertPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );
    }

    public function test_baris_dari_lease_kedaluwarsa_di_dispatch_ulang_setelah_sweep(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $message = $this->createMessage(102, 'diproses', 1, Carbon::parse('2026-12-24 09:59:00', 'UTC'));

        $this->artisan('queue:sweep')->assertSuccessful();

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'menunggu',
            'lease_until' => null,
        ]);
        Queue::assertPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );
    }

    public function test_pesan_menunggu_yang_belum_jatuh_tempo_tidak_di_dispatch(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $message = $this->createMessage(
            103,
            'menunggu',
            1,
            null,
            Carbon::parse('2026-12-24 10:00:01', 'UTC'),
        );

        $this->artisan('queue:sweep')->assertSuccessful();

        Queue::assertNotPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'menunggu',
        ]);
    }

    public function test_pesan_yang_menunggu_konfirmasi_tidak_di_dispatch(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $message = $this->createMessage(104, 'menunggu', 0, null);
        $parseResultId = (int) DB::table('parse_results')->insertGetId([
            'message_id' => $message->id,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'confidence' => 0.9,
            'created_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
        ]);
        DB::table('pending_confirmations')->insert([
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'bot_message_id' => 500,
            'pesan_masuk_id' => $message->id,
            'parse_result_id' => $parseResultId,
            'payload' => '{}',
            'state' => 'menunggu',
            'expires_at' => Carbon::parse('2026-12-24 22:00:00', 'UTC'),
            'created_at' => Carbon::parse('2026-12-24 10:00:00', 'UTC'),
        ]);

        $this->artisan('queue:sweep')->assertSuccessful();

        Queue::assertNotPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'menunggu',
        ]);
    }

    public function test_job_terkirim_dua_kali_tidak_membuat_entri_ganda(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $client = Client::factory()->create();
        $counter = new \stdClass;
        $counter->calls = 0;

        $this->app->instance(MessagePipeline::class, new class($client->id, $counter) implements MessagePipeline
        {
            public function __construct(
                private readonly int $clientId,
                private readonly \stdClass $counter,
            ) {}

            public function process(IncomingMessage $message): void
            {
                $this->counter->calls++;
                $parseResultId = (int) DB::table('parse_results')->insertGetId([
                    'message_id' => $message->id,
                    'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
                    'confidence' => 0.9,
                    'created_at' => now('UTC'),
                ]);

                $schedule = new Schedule([
                    'client_id' => $this->clientId,
                    'job_type' => 'laptop_komputer',
                    'starts_at' => now('UTC')->addDay(),
                    'duration_min' => 60,
                    'time_exact' => true,
                    'problem' => 'Tidak menyala',
                    'status' => 'terjadwal',
                ]);
                app(EntryWriter::class)->create($schedule, 'teknisi:1001', 'bot', $parseResultId);
            }
        });

        $message = $this->createMessage(105, 'menunggu', 0, null);

        $this->artisan('queue:sweep')->assertSuccessful();
        Queue::assertPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );

        (new ProcessIncomingMessage($message->id))->handle(app(MessageProcessor::class));
        (new ProcessIncomingMessage($message->id))->handle(app(MessageProcessor::class));

        $this->assertSame(1, $counter->calls);
        $this->assertDatabaseCount('parse_results', 1);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseCount('entry_versions', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'selesai',
            'attempts' => 1,
        ]);
    }

    public function test_batas_max_attempts_berakhir_gagal_dan_tampil_di_perlu_ditinjau(): void
    {
        Queue::fake();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $this->bindFailingPipeline();

        $message = $this->createMessage(106, 'menunggu', 2, null);

        $this->artisan('queue:sweep')->assertSuccessful();
        Queue::assertPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );

        (new ProcessIncomingMessage($message->id))->handle(app(MessageProcessor::class));

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'gagal',
            'attempts' => 3,
            'last_error' => 'ai_timeout',
        ]);

        $admin = User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=pesan_gagal')
            ->assertOk()
            ->assertInertia(function ($page) use ($message): void {
                $page->where('tab', 'pesan_gagal')
                    ->where('counts.pesan_gagal', 1)
                    ->where('rows.0.message_id', $message->id)
                    ->where('rows.0.status', 'gagal')
                    ->where('rows.0.last_error', 'ai_timeout');
            });
    }

    public function test_pesan_menunggu_yang_sudah_habis_percobaan_ditandai_gagal_tanpa_dispatch(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $message = $this->createMessage(107, 'menunggu', 3, null);

        $this->artisan('queue:sweep')->assertSuccessful();

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'gagal',
            'last_error' => 'max_attempts',
        ]);
        Queue::assertNotPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $message->id,
        );
    }

    public function test_callback_query_menunggu_yang_jatuh_tempo_di_dispatch_ulang_setelah_sweep(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $callback = $this->createCallbackMessage(201, 'menunggu', 0, null);

        $this->artisan('queue:sweep')->assertSuccessful();

        Queue::assertPushed(
            ProcessCallbackQuery::class,
            fn (ProcessCallbackQuery $job): bool => $job->messageId === $callback->id,
        );
        Queue::assertNotPushed(
            ProcessIncomingMessage::class,
            fn (ProcessIncomingMessage $job): bool => $job->messageId === $callback->id,
        );
    }

    public function test_callback_query_lease_kedaluwarsa_di_dispatch_ulang_setelah_sweep(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $callback = $this->createCallbackMessage(
            202,
            'diproses',
            1,
            Carbon::parse('2026-12-24 09:59:00', 'UTC'),
        );

        $this->artisan('queue:sweep')->assertSuccessful();

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $callback->id,
            'status' => 'menunggu',
            'lease_until' => null,
        ]);
        Queue::assertPushed(
            ProcessCallbackQuery::class,
            fn (ProcessCallbackQuery $job): bool => $job->messageId === $callback->id,
        );
    }

    public function test_callback_query_gagal_sementara_dijadwalkan_ulang_dan_diproses_lagi(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $realHandler = app(ScheduleCallbackHandler::class);
        $fail = true;
        $this->app->bind(ScheduleCallbackHandler::class, function () use (&$fail, $realHandler): ScheduleCallbackHandler {
            if ($fail) {
                throw new RuntimeException('gangguan sementara');
            }

            return $realHandler;
        });

        $callback = $this->createCallbackMessage(203, 'menunggu', 0, null);
        $job = new ProcessCallbackQuery($callback->id);

        $job->handle(app(ConfirmationService::class), app(Outbox::class));

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $callback->id,
            'status' => 'menunggu',
            'attempts' => 1,
            'lease_until' => null,
            'last_error' => 'runtimeexception',
            'available_at' => '2026-12-24 10:00:30',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:31', 'UTC'));
        $this->artisan('queue:sweep')->assertSuccessful();
        Queue::assertPushed(
            ProcessCallbackQuery::class,
            fn (ProcessCallbackQuery $pushed): bool => $pushed->messageId === $callback->id,
        );

        $fail = false;
        $job->handle(app(ConfirmationService::class), app(Outbox::class));

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $callback->id,
            'status' => 'selesai',
            'attempts' => 2,
            'lease_until' => null,
            'last_error' => null,
        ]);
        $this->assertDatabaseHas('outbound_messages', [
            'idempotency_key' => "answer:cb:{$callback->id}",
        ]);
    }

    public function test_callback_query_habis_percobaan_ditandai_gagal_tanpa_dispatch(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $callback = $this->createCallbackMessage(204, 'menunggu', 3, null);

        $this->artisan('queue:sweep')->assertSuccessful();

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $callback->id,
            'status' => 'gagal',
            'last_error' => 'max_attempts',
        ]);
        Queue::assertNotPushed(
            ProcessCallbackQuery::class,
            fn (ProcessCallbackQuery $job): bool => $job->messageId === $callback->id,
        );
    }

    private function bindFailingPipeline(): void
    {
        $this->app->instance(MessagePipeline::class, new class implements MessagePipeline
        {
            public function process(IncomingMessage $message): void
            {
                throw new TemporaryProcessingException('ai_timeout');
            }
        });
    }

    private function createMessage(int $updateId, string $status, int $attempts, ?Carbon $leaseUntil, ?Carbon $availableAt = null): IncomingMessage
    {
        return IncomingMessage::query()->create([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'raw_text' => 'Pesan uji',
            'status' => $status,
            'attempts' => $attempts,
            'lease_until' => $leaseUntil,
            'available_at' => $availableAt ?? Carbon::parse('2026-12-24 09:00:00', 'UTC'),
            'received_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
        ]);
    }

    private function createCallbackMessage(int $updateId, string $status, int $attempts, ?Carbon $leaseUntil): IncomingMessage
    {
        return IncomingMessage::query()->create([
            'update_id' => $updateId,
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 500,
            'callback_data' => 'tidak-dikenal',
            'callback_query_id' => 'cbq-'.$updateId,
            'raw_text' => null,
            'status' => $status,
            'attempts' => $attempts,
            'lease_until' => $leaseUntil,
            'available_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
            'received_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
        ]);
    }
}
