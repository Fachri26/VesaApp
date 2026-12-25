<?php

namespace Tests\Feature\Queue;

use App\Jobs\SendOutboundMessage;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Services\Telegram\Processing\PermanentProcessingException;
use App\Services\Telegram\Processing\TemporaryProcessingException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeChannel;
use Tests\TestCase;

class MessageProcessorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_claim_is_exclusive_and_success_marks_selesai(): void
    {
        Queue::fake();
        $calls = 0;

        $this->bindPipeline(function (IncomingMessage $message) use (&$calls): void {
            $calls++;
        });

        $message = $this->createMessage();

        $processor = app(MessageProcessor::class);
        $this->assertTrue($processor->process($message->id));
        $this->assertFalse($processor->process($message->id));

        $fresh = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('selesai', $fresh->status->value);
        $this->assertSame(1, $fresh->attempts);
        $this->assertNull($fresh->lease_until);
        $this->assertNotNull($fresh->processed_at);
        $this->assertSame(1, $calls);
    }

    public function test_temporary_failure_reschedules_with_backoff_and_no_entries(): void
    {
        Queue::fake();

        $this->bindPipeline(function (): void {
            throw new TemporaryProcessingException('ai_unavailable');
        });

        $message = $this->createMessage();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        $fresh = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('menunggu', $fresh->status->value);
        $this->assertSame(1, $fresh->attempts);
        $this->assertSame('ai_unavailable', $fresh->last_error);
        $this->assertNull($fresh->lease_until);
        $this->assertSame('2026-12-24 10:00:30', $fresh->available_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('parse_results', 0);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('outbound_messages', 0);
    }

    public function test_third_temporary_failure_marks_gagal(): void
    {
        Queue::fake();

        $this->bindPipeline(function (): void {
            throw new TemporaryProcessingException('ai_timeout');
        });

        $message = $this->createMessage(['attempts' => 2, 'status' => 'menunggu']);

        app(MessageProcessor::class)->process($message->id);

        $fresh = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('gagal', $fresh->status->value);
        $this->assertSame('ai_timeout', $fresh->last_error);
    }

    public function test_permanent_failure_marks_gagal_without_retry(): void
    {
        Queue::fake();

        $this->bindPipeline(function (): void {
            throw new PermanentProcessingException('invalid_output');
        });

        $message = $this->createMessage();

        app(MessageProcessor::class)->process($message->id);

        $fresh = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('gagal', $fresh->status->value);
        $this->assertSame('invalid_output', $fresh->last_error);
    }

    public function test_success_writes_parse_result_entry_and_outbox_in_one_transaction(): void
    {
        Queue::fake();
        $client = Client::factory()->create();

        $this->bindPipeline(function (IncomingMessage $message) use ($client): void {
            $parseResultId = DB::table('parse_results')->insertGetId([
                'message_id' => $message->id,
                'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
                'masked_text' => 'teks tersamar',
                'confidence' => 0.9,
                'created_at' => now('UTC'),
            ]);

            $schedule = new Schedule([
                'client_id' => $client->id,
                'job_type' => 'laptop_komputer',
                'starts_at' => now('UTC')->addDay(),
                'duration_min' => 60,
                'time_exact' => true,
                'problem' => 'Tidak menyala',
                'status' => 'terjadwal',
            ]);

            app(EntryWriter::class)->create($schedule, 'teknisi:1001', 'bot', $parseResultId);

            app(Outbox::class)->enqueue(
                'reply:'.$message->update_id,
                (int) $message->chat_id,
                'teks',
                ['text' => 'Tersimpan'],
                (int) $message->telegram_id,
            );
        });

        $message = $this->createMessage();

        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        $this->assertDatabaseCount('parse_results', 1);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseCount('entry_versions', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseCount('outbound_messages', 1);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'selesai',
        ]);
        Queue::assertPushed(SendOutboundMessage::class, 1);
    }

    public function test_rollback_on_failure_leaves_no_partial_entries(): void
    {
        $channel = new FakeChannel;
        $this->app->instance(ChannelInterface::class, $channel);
        $client = Client::factory()->create();

        $this->bindPipeline(function (IncomingMessage $message) use ($client): void {
            DB::table('parse_results')->insert([
                'message_id' => $message->id,
                'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
                'confidence' => 0.5,
                'created_at' => now('UTC'),
            ]);

            $schedule = new Schedule([
                'client_id' => $client->id,
                'job_type' => 'laptop_komputer',
                'starts_at' => now('UTC')->addDay(),
                'duration_min' => 60,
                'time_exact' => true,
                'status' => 'terjadwal',
            ]);
            app(EntryWriter::class)->create($schedule, 'teknisi:1001', 'bot');

            app(Outbox::class)->enqueue('reply:partial', (int) $message->chat_id, 'teks', ['text' => 'ok']);

            throw new TemporaryProcessingException('boom');
        });

        $message = $this->createMessage();

        app(MessageProcessor::class)->process($message->id);

        $this->assertDatabaseCount('parse_results', 0);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('entry_versions', 0);
        $this->assertDatabaseCount('outbound_messages', 0);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $message->id,
            'status' => 'menunggu',
            'last_error' => 'boom',
        ]);
        $this->assertSame([], $channel->calls);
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
     * @param  array<string, mixed>  $overrides
     */
    private function createMessage(array $overrides = []): IncomingMessage
    {
        return IncomingMessage::query()->create(array_merge([
            'update_id' => random_int(100000, 999999999),
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 10,
            'raw_text' => 'Pesan uji',
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC')->subMinute(),
            'received_at' => now('UTC'),
        ], $overrides));
    }
}
