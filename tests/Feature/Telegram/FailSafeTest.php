<?php

namespace Tests\Feature\Telegram;

use App\Jobs\ProcessCallbackQuery;
use App\Jobs\ProcessIncomingMessage;
use App\Jobs\SendAckIfSlow;
use App\Models\IncomingMessage;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\Guards\AckResponder;
use App\Services\Telegram\Guards\AiUnavailableGuard;
use App\Services\Telegram\Guards\NonTextGuard;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FailSafeTest extends TestCase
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

    public function test_non_text_update_is_skipped_without_ai_call_or_entry(): void
    {
        $calls = 0;
        $this->bindPipeline(function () use (&$calls): void {
            $calls++;
        });

        $message = $this->incoming([
            'update_kind' => 'photo',
            'raw_text' => null,
        ]);

        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        $fresh = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('dilewati', $fresh->status->value);
        $this->assertNotNull($fresh->processed_at);
        $this->assertSame(0, $calls);
        $this->assertDatabaseCount('parse_results', 0);
        $this->assertDatabaseCount('schedules', 0);

        $payload = $this->outboundPayload("nontext:{$message->update_id}");
        $this->assertStringContainsString('belum didukung', $payload['text']);
    }

    public function test_long_message_warns_and_waits_for_confirmation_before_processing(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $calls = 0;
        $this->bindPipeline(function () use (&$calls): void {
            $calls++;
        });

        $short = $this->incoming(['raw_text' => str_repeat('a', 3900)]);
        $this->assertTrue(app(MessageProcessor::class)->process($short->id));
        $this->assertSame(1, $calls);
        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($short->id)->status->value);

        $long = $this->incoming(['raw_text' => str_repeat('b', 3901)]);
        $this->assertTrue(app(MessageProcessor::class)->process($long->id));

        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('schedules', 0);
        $row = DB::table('pending_confirmations')->where('pesan_masuk_id', $long->id)->first();
        $this->assertNotNull($row);
        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('pesan_panjang', $payload['jenis']);

        $question = $this->outboundPayload("confirm:{$row->id}:question");
        $this->assertStringContainsString('Pesan panjang, mungkin terpotong', $question['text']);
        $this->assertStringContainsString(ConfirmationService::NOTICE, $question['text']);
        $this->assertSame('Lanjutkan', $question['buttons'][0][0]['text']);
        $this->assertSame('Batal', $question['buttons'][0][1]['text']);

        $callback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$row->id}:ya",
            'callback_query_id' => 'cbq-long',
            'raw_text' => null,
        ]);

        (new ProcessCallbackQuery($callback->id))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );

        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $row->id)->value('state'));
        $reopened = IncomingMessage::query()->findOrFail($long->id);
        $this->assertSame('menunggu', $reopened->status->value);
        $this->assertSame(1, $calls);
        Queue::assertPushed(ProcessIncomingMessage::class, fn (ProcessIncomingMessage $job) => $job->messageId === $long->id && $job->allowLong === true);

        $this->assertTrue(app(MessageProcessor::class)->process($long->id, true));
        $this->assertSame(2, $calls);
        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($long->id)->status->value);

        $boundary = $this->incoming(['raw_text' => str_repeat('c', 4000)]);
        $this->assertTrue(app(MessageProcessor::class)->process($boundary->id));
        $this->assertSame(2, $calls);
        $boundaryRow = DB::table('pending_confirmations')->where('pesan_masuk_id', $boundary->id)->first();
        $this->assertNotNull($boundaryRow);
        $this->assertSame(
            'pesan_panjang',
            json_decode((string) $boundaryRow->payload, true, 512, JSON_THROW_ON_ERROR)['jenis'],
        );
    }

    public function test_ai_unavailable_after_three_attempts_marks_gagal_and_replies_manual(): void
    {
        $this->bindPipeline(function (): void {
            throw new AiUnavailableException('kuota habis token rahasia');
        });

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'UTC'));
        $message = $this->incoming(['raw_text' => 'Pesan asli teknisi']);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->assertTrue(app(MessageProcessor::class)->process($message->id));
            $fresh = IncomingMessage::query()->findOrFail($message->id);
            $this->assertSame('ai_unavailable', $fresh->last_error);
            $this->assertSame('Pesan asli teknisi', $fresh->raw_text);

            if ($attempt < 3) {
                $this->assertSame('menunggu', $fresh->status->value);
                Carbon::setTestNow(CarbonImmutable::now('UTC')->addSeconds(31));
            } else {
                $this->assertSame('gagal', $fresh->status->value);
            }
        }

        $payload = $this->outboundPayload("ai_unavailable:{$message->update_id}");
        $this->assertStringContainsString('manual lewat web', $payload['text']);
        $this->assertStringNotContainsString('token rahasia', $payload['text']);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertSame(1, DB::table('outbound_messages')->count());
    }

    public function test_slow_message_gets_ack_once_and_fast_message_does_not(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'UTC'));
        $fast = $this->incoming(['raw_text' => 'Cepat', 'status' => 'selesai', 'processed_at' => now('UTC')->format('Y-m-d H:i:sP')]);
        $this->assertFalse(app(AckResponder::class)->handle($fast->id));

        $slow = $this->incoming(['raw_text' => 'Lambat', 'status' => 'diproses']);
        $this->assertFalse(app(AckResponder::class)->handle($slow->id));

        Carbon::setTestNow(CarbonImmutable::now('UTC')->addSeconds(4));
        $this->assertTrue(app(AckResponder::class)->handle($slow->id));
        $this->assertTrue(app(AckResponder::class)->handle($slow->id));

        $rows = DB::table('outbound_messages')->where('idempotency_key', "ack:{$slow->update_id}")->get();
        $this->assertCount(1, $rows);
        $payload = json_decode((string) $rows->first()->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Diterima, sedang diproses', $payload['text']);
        $this->assertStringContainsString(AiUnavailableGuard::REPLY, AiUnavailableGuard::REPLY);
        $this->assertStringContainsString(NonTextGuard::REPLY, NonTextGuard::REPLY);

        (new ProcessIncomingMessage($slow->id))->handle(app(MessageProcessor::class));
        Queue::assertPushed(SendAckIfSlow::class, fn (SendAckIfSlow $job) => $job->messageId === $slow->id);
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

    /**
     * @return array<string, mixed>
     */
    private function outboundPayload(string $key): array
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', $key)->first();
        $this->assertNotNull($row, "Outbound {$key} tidak ditemukan.");

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    }

    private function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (850000 + $sequence);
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
}
