<?php

namespace Tests\Feature\Queue;

use App\Jobs\SendOutboundMessage;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\OutboundMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Messaging\Exceptions\RateLimitedException;
use App\Services\Messaging\Exceptions\TelegramApiException;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeChannel;
use Tests\TestCase;

class OutboxTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_enqueue_dengan_pecahan_detik_tidak_membulatkan_available_at_ke_depan(): void
    {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00.750000', 'UTC'));
        $this->app->instance(ChannelInterface::class, new FakeChannel);

        $row = app(Outbox::class)->enqueue('pecahan-detik', 1001, 'teks', ['text' => 'Halo']);

        $this->assertNotNull($row);
        $availableAt = (string) DB::table('outbound_messages')->where('id', $row->id)->value('available_at');
        $this->assertStringStartsWith('2026-12-24 10:00:00', $availableAt);
    }

    public function test_duplicate_idempotency_key_only_creates_one_row(): void
    {
        $this->app->instance(ChannelInterface::class, new FakeChannel);
        $outbox = app(Outbox::class);

        $first = $outbox->enqueue('kunci-sama', 1001, 'teks', ['text' => 'Halo']);
        $second = $outbox->enqueue('kunci-sama', 1001, 'teks', ['text' => 'Halo']);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertDatabaseCount('outbound_messages', 1);
    }

    public function test_500_failure_retries_without_duplicate_and_entry_stays_committed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $client = Client::factory()->create();
        $channel = new FakeChannel;
        $channel->failWith[] = new TelegramApiException('gagal', 500);
        $this->app->instance(ChannelInterface::class, $channel);

        $this->bindSuccessPipeline($client->id);
        $message = $this->createMessage();

        app(MessageProcessor::class)->process($message->id);

        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseHas('pesan_masuk', ['id' => $message->id, 'status' => 'selesai']);
        $outbound = OutboundMessage::query()->firstOrFail();
        $this->assertSame('menunggu', $outbound->status->value);
        $this->assertSame(1, $outbound->attempts);
        $this->assertSame('send_failed', $outbound->last_error);
        $this->assertSame(1, count($channel->calls));

        DB::table('outbound_messages')->where('id', $outbound->id)->update([
            'available_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
        ]);

        app()->call([new SendOutboundMessage($outbound->id), 'handle']);

        $fresh = OutboundMessage::query()->findOrFail($outbound->id);
        $this->assertSame('terkirim', $fresh->status->value);
        $this->assertSame(2, $fresh->attempts);
        $this->assertSame(2, count($channel->calls));
        $this->assertDatabaseCount('outbound_messages', 1);
    }

    public function test_429_reschedules_using_retry_after(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $client = Client::factory()->create();
        $channel = new FakeChannel;
        $channel->failWith[] = new RateLimitedException(45);
        $this->app->instance(ChannelInterface::class, $channel);

        $this->bindSuccessPipeline($client->id);
        $message = $this->createMessage();

        app(MessageProcessor::class)->process($message->id);

        $outbound = OutboundMessage::query()->firstOrFail();
        $this->assertSame('menunggu', $outbound->status->value);
        $this->assertSame('rate_limited', $outbound->last_error);
        $this->assertSame('2026-12-24 10:00:45', $outbound->available_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('pesan_masuk', ['id' => $message->id, 'status' => 'selesai']);
    }

    public function test_403_is_permanent_and_never_retried(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $client = Client::factory()->create();
        $channel = new FakeChannel;
        $channel->failWith[] = new BotBlockedException;
        $this->app->instance(ChannelInterface::class, $channel);

        $this->bindSuccessPipeline($client->id);
        $message = $this->createMessage();

        app(MessageProcessor::class)->process($message->id);

        $outbound = OutboundMessage::query()->firstOrFail();
        $this->assertSame('gagal', $outbound->status->value);
        $this->assertSame(1, $outbound->attempts);
        $this->assertSame('bot_blocked', $outbound->last_error);

        app()->call([new SendOutboundMessage($outbound->id), 'handle']);

        $this->assertSame(1, count($channel->calls));
        $this->assertSame(1, OutboundMessage::query()->firstOrFail()->attempts);
    }

    public function test_buttons_payload_is_sent_through_channel(): void
    {
        $channel = new FakeChannel;
        $this->app->instance(ChannelInterface::class, $channel);
        $outbox = app(Outbox::class);

        $row = $outbox->enqueue('tombol-1', 1001, 'tombol', [
            'text' => 'Pilih',
            'buttons' => [[['text' => 'Ya', 'callback_data' => 'c:1:ya:A']]],
        ]);

        $this->assertNotNull($row);
        $this->assertSame('terkirim', $row->status->value);
        $this->assertSame(1, count($channel->calls));
        $this->assertSame('tombol', $channel->calls[0]['kind']);
        $this->assertSame('Pilih', $channel->calls[0]['message']->text);
    }

    private function bindSuccessPipeline(int $clientId): void
    {
        $this->app->instance(MessagePipeline::class, new class($clientId) implements MessagePipeline
        {
            public function __construct(private readonly int $clientId) {}

            public function process(IncomingMessage $message): void
            {
                $parseResultId = DB::table('parse_results')->insertGetId([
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
            }
        });
    }

    private function createMessage(): IncomingMessage
    {
        return IncomingMessage::query()->create([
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
        ]);
    }
}
