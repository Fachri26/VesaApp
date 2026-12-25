<?php

namespace Tests\Feature\Acceptance\F1;

use App\Jobs\ProcessIncomingMessage;
use App\Models\IncomingMessage;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('acceptance-f1')]
class FailSafeAcceptanceTest extends TestCase
{
    use F1AcceptanceHelpers;
    use RefreshDatabase;

    private const SECRET = 'secret-webhook-uji-bukan-rahasia';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.webhook_secret_previous' => null,
            'telegram.mode' => 'webhook',
        ]);
    }

    protected function tearDown(): void
    {
        $this->unfreeze();
        parent::tearDown();
    }

    public function test_unregistered_sender_is_ignored_and_logged_without_text(): void
    {
        $this->registerUser(1001);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $this->textUpdate(970001, 9999, 'Isi rahasia dari akun asing'), $headers)
            ->assertOk()
            ->assertExactJson(['ok' => true]);
        $this->postJson('/telegram/webhook', $this->textUpdate(970002, 9999, 'Pesan kedua di hari sama'), $headers)
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('unregistered_sender_logs', 1);

        $log = DB::table('unregistered_sender_logs')->first();
        $this->assertSame(9999, (int) $log->telegram_id);
        $columns = array_keys((array) $log);
        $this->assertNotContains('raw_text', $columns);
        $this->assertNotContains('content_hash', $columns);
        $this->assertNotContains('callback_data', $columns);

        Queue::assertNotPushed(ProcessIncomingMessage::class);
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
        $this->assertStringContainsString('belum didukung', $this->outboundPayload("nontext:{$message->update_id}")['text']);
    }

    public function test_ai_unavailable_after_three_attempts_marks_gagal_and_replies_manual(): void
    {
        $this->bindPipeline(function (): void {
            throw new AiUnavailableException('kuota habis token rahasia');
        });

        $this->freezeAt('2026-12-24 17:00:00');
        $message = $this->incoming(['raw_text' => 'Pesan asli teknisi']);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->assertTrue(app(MessageProcessor::class)->process($message->id));
            $fresh = IncomingMessage::query()->findOrFail($message->id);
            $this->assertSame('ai_unavailable', $fresh->last_error);
            $this->assertSame('Pesan asli teknisi', $fresh->raw_text);

            if ($attempt < 3) {
                $this->assertSame('menunggu', $fresh->status->value);
                $this->freezeAt($attempt === 1 ? '2026-12-24 17:00:31' : '2026-12-24 17:01:10');
            } else {
                $this->assertSame('gagal', $fresh->status->value);
            }
        }

        $payload = $this->outboundPayload("ai_unavailable:{$message->update_id}");
        $this->assertStringContainsString('manual lewat web', $payload['text']);
        $this->assertStringNotContainsString('token rahasia', $payload['text']);
        $this->assertDatabaseCount('schedules', 0);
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
}
