<?php

namespace Tests\Feature\Bot;

use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Bot\CommandRouter;
use App\Services\Bot\Handlers\EditEntryHandler;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_jadwal_at_2330_utc_shows_next_wib_day_without_cancelled_and_marks_tentative(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 23:30:00', 'UTC'));
        $client = $this->client('Bu Contoh');
        $pipelineCalls = 0;
        $this->bindPipeline(function () use (&$pipelineCalls): void {
            $pipelineCalls++;
        });

        $this->insertSchedule($client, 'J-12', '2026-12-25 01:00:00+00:00', 'terjadwal');
        $this->insertSchedule($client, 'J-13', '2026-12-25 00:00:00+00:00', 'tentatif', [
            'window_end' => '2026-12-25 04:00:00+00:00',
            'time_exact' => false,
        ]);
        $this->insertSchedule($client, 'J-14', '2026-12-25 02:00:00+00:00', 'dibatalkan', [
            'deleted_at' => '2026-12-24 10:00:00+00:00',
        ]);
        $this->insertSchedule($client, 'J-15', '2026-12-24 01:00:00+00:00', 'terjadwal');

        $message = $this->incoming(['raw_text' => '/jadwal']);
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        $this->assertSame(0, $pipelineCalls);
        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($message->id)->status->value);

        $text = (string) $this->outboundPayload("cmd:{$message->update_id}:reply")['text'];
        $this->assertStringContainsString('25 Desember 2026', $text);
        $this->assertStringContainsString('J-12', $text);
        $this->assertStringContainsString('J-13', $text);
        $this->assertStringContainsString('belum pasti', $text);
        $this->assertStringContainsString('Bu Contoh', $text);
        $this->assertStringNotContainsString('J-14', $text);
        $this->assertStringNotContainsString('J-15', $text);
        $this->assertLessThan(strpos($text, 'J-12'), strpos($text, 'J-13'));
    }

    public function test_selesai_command_sets_completed_on_wib_date_and_repeat_is_noop(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-25 01:00:00', 'UTC'));
        $client = $this->client('Bu Contoh');
        $schedule = $this->insertSchedule($client, 'J-12', '2026-12-25 02:00:00+00:00', 'terjadwal');

        $first = $this->incoming(['raw_text' => 'selesai J-12']);
        $this->assertTrue(app(CommandRouter::class)->handle($first));

        $fresh = Schedule::query()->findOrFail($schedule->id);
        $this->assertSame('selesai', $fresh->status->value);
        $this->assertSame('2026-12-25', $fresh->completed_on->format('Y-m-d'));
        $this->assertSame(2, $fresh->version);

        $audits = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->get();
        $this->assertCount(1, $audits);
        $this->assertSame('1001', $audits->first()->actor);
        $this->assertSame('schedule.updated', $audits->first()->action);

        $second = $this->incoming(['raw_text' => 'selesai J-12']);
        $this->assertTrue(app(CommandRouter::class)->handle($second));

        $again = Schedule::query()->findOrFail($schedule->id);
        $this->assertSame('selesai', $again->status->value);
        $this->assertSame(2, $again->version);
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertStringContainsString('sudah selesai', (string) $this->outboundPayload("cmd:{$second->update_id}:reply")['text']);
    }

    public function test_reply_batal_cancels_only_that_schedule_and_ubah_without_reference_lists_three_plus_other(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-25 01:00:00', 'UTC'));
        $client = $this->client('Bu Contoh');
        $first = $this->insertSchedule($client, 'J-12', '2026-12-25 02:00:00+00:00', 'terjadwal');
        $second = $this->insertSchedule($client, 'J-13', '2026-12-25 03:00:00+00:00', 'terjadwal');
        foreach (['J-20', 'J-21', 'J-22'] as $index => $code) {
            $this->insertSchedule($client, $code, '2026-12-26 0'.($index + 1).':00:00+00:00', 'terjadwal');
        }

        $this->insertOutbound('reply:j-12', 1001, 500, 1001, 'Jadwal tersimpan: J-12');
        $batal = $this->incoming(['raw_text' => 'batal', 'reply_to_message_id' => 500]);
        $this->assertTrue(app(CommandRouter::class)->handle($batal));

        $cancelled = Schedule::query()->withTrashed()->findOrFail($first->id);
        $this->assertSame('dibatalkan', $cancelled->status->value);
        $this->assertNotNull($cancelled->deleted_at);
        $this->assertSame(2, $cancelled->version);
        $audit = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $first->id)->first();
        $this->assertSame('1001', $audit->actor);
        $this->assertStringContainsString('J-12', (string) $this->outboundPayload("cmd:{$batal->update_id}:reply")['text']);

        $untouched = Schedule::query()->findOrFail($second->id);
        $this->assertSame('terjadwal', $untouched->status->value);
        $this->assertNull($untouched->deleted_at);
        $this->assertSame(1, $untouched->version);

        $ubah = $this->incoming(['raw_text' => 'ubah']);
        $this->assertTrue(app(CommandRouter::class)->handle($ubah));
        $payload = $this->outboundPayload("cmd:{$ubah->update_id}:reply");
        $rows = $payload['buttons'];
        $this->assertCount(4, $rows);
        $this->assertCount(3, array_filter($rows, fn (array $row) => $row[0]['text'] !== 'Lainnya'));
        $this->assertSame('Lainnya', $rows[3][0]['text']);
        $this->assertSame('j:0:lainnya:0', $rows[3][0]['callback_data']);

        $schedule = $this->insertSchedule($client, 'J-30', '2026-12-27 02:00:00+00:00', 'terjadwal');
        $handler = app(EditEntryHandler::class);
        $ok = $handler->applyUpdate($schedule, 1, ['location' => 'Jl. Baru No. 1'], $this->incoming(['raw_text' => 'ubah J-30 lokasi Jl. Baru No. 1']));
        $this->assertStringContainsString('diperbarui', $ok['text']);
        $this->assertSame(2, Schedule::query()->findOrFail($schedule->id)->version);

        $stale = $handler->applyUpdate($schedule, 1, ['location' => 'Jl. Lama'], $this->incoming(['raw_text' => 'ubah J-30 lokasi Jl. Lama']));
        $this->assertStringContainsString('sudah diubah di tempat lain', $stale['text']);
        $this->assertStringContainsString('Jl. Baru No. 1', $stale['text']);
        $latest = Schedule::query()->findOrFail($schedule->id);
        $this->assertSame('Jl. Baru No. 1', $latest->location);
        $this->assertSame(2, $latest->version);
    }

    public function test_j_batal_callback_validates_version_owner_and_c_answered_stays_rejected(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-25 01:00:00', 'UTC'));
        $client = $this->client('Bu Contoh');
        $schedule = $this->insertSchedule($client, 'J-12', '2026-12-25 02:00:00+00:00', 'terjadwal');
        $this->insertOutbound('reply:j-12', 1001, 700, 1001, 'Jadwal tersimpan: J-12');

        $foreign = $this->callbackMessage('j:'.$schedule->id.':batal:1', 700, 2002, 2002, 'cbq-foreign');
        $this->runCallback($foreign->id);
        $this->assertSame(1, Schedule::query()->withTrashed()->findOrFail($schedule->id)->version);
        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText($foreign->id));

        $oldVersion = $this->callbackMessage('j:'.$schedule->id.':batal:9', 700, 1001, 1001, 'cbq-old');
        $this->runCallback($oldVersion->id);
        $this->assertSame('terjadwal', Schedule::query()->withTrashed()->findOrFail($schedule->id)->status->value);
        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText($oldVersion->id));

        $ok = $this->callbackMessage('j:'.$schedule->id.':batal:1', 700, 1001, 1001, 'cbq-ok');
        $this->runCallback($ok->id);

        $fresh = Schedule::query()->withTrashed()->findOrFail($schedule->id);
        $this->assertSame('dibatalkan', $fresh->status->value);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertSame(2, $fresh->version);
        $audit = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->first();
        $this->assertSame('1001', $audit->actor);
        $this->assertSame('Jadwal dibatalkan.', $this->answerText($ok->id));
        $this->assertStringContainsString('dibatalkan', (string) $this->outboundPayload("cb:edit:{$ok->id}")['text']);

        $cMessage = $this->callbackMessage('c:999:dijawab', 700, 1001, 1001, 'cbq-c');
        $this->runCallback($cMessage->id);
        $this->assertSame('tombol ini sudah tidak berlaku', $this->answerText($cMessage->id));
    }

    public function test_besok_shows_next_day_and_bantuan_lists_commands_without_ai(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 23:30:00', 'UTC'));
        $client = $this->client('Bu Contoh');
        $pipelineCalls = 0;
        $this->bindPipeline(function () use (&$pipelineCalls): void {
            $pipelineCalls++;
        });

        $this->insertSchedule($client, 'J-40', '2026-12-25 18:00:00+00:00', 'terjadwal');
        $this->insertSchedule($client, 'J-41', '2026-12-25 03:00:00+00:00', 'terjadwal');

        $besok = $this->incoming(['raw_text' => '/besok']);
        $this->assertTrue(app(MessageProcessor::class)->process($besok->id));
        $besokText = (string) $this->outboundPayload("cmd:{$besok->update_id}:reply")['text'];
        $this->assertStringContainsString('26 Desember 2026', $besokText);
        $this->assertStringContainsString('J-40', $besokText);
        $this->assertStringNotContainsString('J-41', $besokText);

        $bantuan = $this->incoming(['raw_text' => '/bantuan']);
        $this->assertTrue(app(MessageProcessor::class)->process($bantuan->id));
        $bantuanText = (string) $this->outboundPayload("cmd:{$bantuan->update_id}:reply")['text'];
        $this->assertStringContainsString('/jadwal', $bantuanText);
        $this->assertStringContainsString('/besok', $bantuanText);
        $this->assertStringContainsString('batal J-12', $bantuanText);

        $this->assertSame(0, $pipelineCalls);
        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($besok->id)->status->value);
        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($bantuan->id)->status->value);
    }

    private function bindPipeline(callable $callback): void
    {
        $this->app->instance(MessagePipeline::class, new class($callback) implements MessagePipeline
        {
            public function __construct(private readonly mixed $callback) {}

            public function process(IncomingMessage $message): void
            {
                ($this->callback)($message);
            }
        });
    }

    private function runCallback(int $messageId): void
    {
        (new ProcessCallbackQuery($messageId))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );
    }

    private function answerText(int $messageId): ?string
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', "answer:cb:{$messageId}")->first();

        if ($row === null) {
            return null;
        }

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['text'] ?? null;
    }

    private function callbackMessage(string $data, int $messageId, int $telegramId, int $chatId, string $queryId): IncomingMessage
    {
        return $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => $messageId,
            'callback_data' => $data,
            'callback_query_id' => $queryId,
            'telegram_id' => $telegramId,
            'chat_id' => $chatId,
            'raw_text' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function outboundPayload(string $key): array
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', $key)->first();
        $this->assertNotNull($row, "Outbound {$key} tidak ditemukan.");

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    }

    private function insertOutbound(string $key, int $chatId, int $telegramMessageId, ?int $telegramId, string $text): void
    {
        $now = CarbonImmutable::now('UTC');
        DB::table('outbound_messages')->insert([
            'idempotency_key' => $key,
            'telegram_id' => $telegramId,
            'chat_id' => $chatId,
            'telegram_message_id' => $telegramMessageId,
            'kind' => 'tombol',
            'payload' => json_encode(['text' => $text, 'buttons' => []], JSON_THROW_ON_ERROR),
            'status' => 'terkirim',
            'attempts' => 1,
            'available_at' => $now,
            'sent_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function insertSchedule(Client $client, string $code, string $startsAt, string $status, array $overrides = []): Schedule
    {
        $id = DB::table('schedules')->insertGetId(array_merge([
            'code' => $code,
            'client_id' => $client->id,
            'contact_id' => null,
            'job_type' => 'laptop_komputer',
            'starts_at' => $startsAt,
            'window_end' => null,
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati No. 7',
            'problem' => 'Servis laptop',
            'status' => $status,
            'completed_on' => null,
            'version' => 1,
            'deleted_at' => null,
            'reminder_enabled' => true,
        ], $overrides));

        return Schedule::query()->withTrashed()->findOrFail($id);
    }

    private function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (880000 + $sequence);
        $sequence++;
        $data = array_merge([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 10,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => 'Halo',
            'content_hash' => null,
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC')->format('Y-m-d H:i:sP'),
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ], $overrides);

        $id = DB::table('pesan_masuk')->insertGetId($data);

        return IncomingMessage::query()->findOrFail($id);
    }

    private function client(string $name): Client
    {
        return Client::query()->create([
            'type' => 'perorangan',
            'name' => $name,
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);
    }
}
