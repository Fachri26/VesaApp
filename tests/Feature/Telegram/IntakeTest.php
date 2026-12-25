<?php

namespace Tests\Feature\Telegram;

use App\Jobs\ProcessIncomingMessage;
use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Services\Telegram\UpdateIntake;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

class IntakeTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-webhook-uji-bukan-rahasia';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.webhook_secret_previous' => null,
            'telegram.mode' => 'webhook',
        ]);
    }

    public function test_webhook_rejects_missing_or_wrong_secret_with_403_and_no_rows(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $update = $this->textUpdate(100, 1001, 'Halo');

        $this->postJson('/telegram/webhook', $update)
            ->assertStatus(403)
            ->assertContent('');

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => 'secret-salah',
        ])->assertStatus(403)->assertContent('');

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('unregistered_sender_logs', 0);
        Queue::assertNotPushed(ProcessIncomingMessage::class);
    }

    public function test_webhook_fails_closed_when_secret_is_not_configured(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        config([
            'services.telegram.webhook_secret' => null,
            'services.telegram.webhook_secret_previous' => '',
        ]);

        $this->postJson('/telegram/webhook', $this->textUpdate(101, 1001, 'Halo'), [
            'X-Telegram-Bot-Api-Secret-Token' => '',
        ])->assertStatus(403);

        $this->postJson('/telegram/webhook', $this->textUpdate(102, 1001, 'Halo'), [
            'X-Telegram-Bot-Api-Secret-Token' => 'apa-saja',
        ])->assertStatus(403);

        $this->assertDatabaseCount('pesan_masuk', 0);
    }

    public function test_webhook_accepts_previous_secret_during_rotation(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        config(['services.telegram.webhook_secret_previous' => 'secret-lama']);

        $this->postJson('/telegram/webhook', $this->textUpdate(110, 1001, 'Dengan secret lama'), [
            'X-Telegram-Bot-Api-Secret-Token' => 'secret-lama',
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->postJson('/telegram/webhook', $this->textUpdate(111, 1001, 'Dengan secret baru'), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 2);
    }

    public function test_webhook_rejects_invalid_json_and_non_integer_update_id_with_400(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->call('POST', '/telegram/webhook', [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), '{bukan-json')
            ->assertStatus(400);

        $this->postJson('/telegram/webhook', ['update_id' => '123', 'message' => []], $headers)
            ->assertStatus(400);

        $this->postJson('/telegram/webhook', ['update_id' => 1.5], $headers)
            ->assertStatus(400);

        $this->postJson('/telegram/webhook', [], $headers)
            ->assertStatus(400);

        $this->assertDatabaseCount('pesan_masuk', 0);
    }

    public function test_webhook_rejects_oversized_body_with_413(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        config(['vesa.timeouts.webhook_max_body_bytes' => 64]);

        $update = $this->textUpdate(120, 1001, str_repeat('a', 200));

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertStatus(413);

        $this->assertDatabaseCount('pesan_masuk', 0);
    }

    public function test_webhook_returns_404_when_mode_is_polling(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        config(['telegram.mode' => 'polling']);

        $this->postJson('/telegram/webhook', $this->textUpdate(130, 1001, 'Halo'), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertStatus(404);

        $this->assertDatabaseCount('pesan_masuk', 0);
    }

    public function test_webhook_is_throttled(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        config(['telegram.webhook.rate_limit_per_minute' => 2]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $this->textUpdate(140, 1001, 'Satu'), $headers)->assertOk();
        $this->postJson('/telegram/webhook', $this->textUpdate(141, 1001, 'Dua'), $headers)->assertOk();
        $this->postJson('/telegram/webhook', $this->textUpdate(142, 1001, 'Tiga'), $headers)->assertStatus(429);

        $this->assertDatabaseCount('pesan_masuk', 2);
    }

    public function test_duplicate_update_id_is_stored_once_and_dispatched_once(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $update = $this->textUpdate(200, 1001, 'Pesan yang sama');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $update, $headers)->assertOk()->assertExactJson(['ok' => true]);
        $this->postJson('/telegram/webhook', $update, $headers)->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 1);

        $message = IncomingMessage::query()->firstOrFail();
        $this->assertSame(200, $message->update_id);
        Queue::assertPushed(ProcessIncomingMessage::class, 1);
        Queue::assertPushed(ProcessIncomingMessage::class, fn (ProcessIncomingMessage $job) => $job->messageId === $message->id);
    }

    public function test_registered_text_message_is_stored_with_expected_fields_and_hash(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $update = [
            'update_id' => 300,
            'message' => [
                'message_id' => 55,
                'from' => ['id' => 1001, 'first_name' => 'Budi'],
                'chat' => ['id' => 1001, 'type' => 'private'],
                'date' => 1_797_000_000,
                'reply_to_message' => ['message_id' => 42],
                'text' => 'Jadwal besok jam 9',
            ],
        ];

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);

        $message = IncomingMessage::query()->firstOrFail();

        $this->assertSame(300, $message->update_id);
        $this->assertSame('message', $message->update_type);
        $this->assertSame('text', $message->update_kind);
        $this->assertSame(1001, $message->telegram_id);
        $this->assertSame(1001, $message->chat_id);
        $this->assertSame(55, $message->message_id);
        $this->assertSame(42, $message->reply_to_message_id);
        $this->assertNull($message->callback_data);
        $this->assertSame('Jadwal besok jam 9', $message->raw_text);
        $this->assertSame(hash('sha256', 'Jadwal besok jam 9'), $message->content_hash);
        $this->assertSame('menunggu', $message->status->value);
    }

    public function test_non_text_message_is_stored_with_null_text_and_original_kind(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $update = [
            'update_id' => 310,
            'message' => [
                'message_id' => 56,
                'from' => ['id' => 1001, 'first_name' => 'Budi'],
                'chat' => ['id' => 1001, 'type' => 'private'],
                'date' => 1_797_000_000,
                'photo' => [['file_id' => 'abc', 'width' => 100, 'height' => 100]],
                'caption' => 'Foto kerusakan',
            ],
        ];

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk();

        $message = IncomingMessage::query()->firstOrFail();

        $this->assertSame('message', $message->update_type);
        $this->assertSame('photo', $message->update_kind);
        $this->assertNull($message->raw_text);
        $this->assertNull($message->content_hash);
    }

    public function test_callback_query_is_stored_with_callback_data(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $update = [
            'update_id' => 320,
            'callback_query' => [
                'id' => 'cbq-1',
                'from' => ['id' => 1001, 'first_name' => 'Budi'],
                'message' => [
                    'message_id' => 77,
                    'chat' => ['id' => 1001, 'type' => 'private'],
                    'date' => 1_797_000_000,
                    'reply_to_message' => ['message_id' => 70],
                ],
                'data' => 'c:12:ya:A',
            ],
        ];

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk();

        $message = IncomingMessage::query()->firstOrFail();

        $this->assertSame('callback_query', $message->update_type);
        $this->assertSame('callback_query', $message->update_kind);
        $this->assertSame(1001, $message->telegram_id);
        $this->assertSame(1001, $message->chat_id);
        $this->assertSame(77, $message->message_id);
        $this->assertSame(70, $message->reply_to_message_id);
        $this->assertSame('c:12:ya:A', $message->callback_data);
        $this->assertNull($message->raw_text);
        $this->assertNull($message->content_hash);
    }

    public function test_unregistered_sender_is_ignored_and_logged_once_per_day_without_text(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $this->textUpdate(400, 9999, 'Isi rahasia dari akun asing'), $headers)
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        $this->postJson('/telegram/webhook', $this->textUpdate(401, 9999, 'Pesan kedua di hari sama'), $headers)
            ->assertOk();

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('unregistered_sender_logs', 1);

        $log = DB::table('unregistered_sender_logs')->first();
        $this->assertSame(9999, (int) $log->telegram_id);

        $received = new \DateTimeImmutable($log->received_at);
        $expires = new \DateTimeImmutable($log->expires_at);
        $this->assertEqualsWithDelta(30.0, ($expires->getTimestamp() - $received->getTimestamp()) / 86400, 0.01);

        $columns = array_keys((array) $log);
        $this->assertNotContains('raw_text', $columns);
        $this->assertNotContains('content_hash', $columns);
        $this->assertNotContains('callback_data', $columns);

        Queue::assertNotPushed(ProcessIncomingMessage::class);
    }

    public function test_revoked_user_is_treated_as_unregistered(): void
    {
        Queue::fake();
        $this->registerUser(1002, revoked: true);

        $this->postJson('/telegram/webhook', $this->textUpdate(410, 1002, 'Halo'), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk();

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseHas('unregistered_sender_logs', ['telegram_id' => 1002]);
    }

    public function test_other_updates_are_stored_only_when_sender_is_known(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', [
            'update_id' => 500,
            'poll' => ['id' => 'poll-1', 'question' => '?', 'options' => []],
        ], $headers)->assertOk();

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('unregistered_sender_logs', 0);

        $this->postJson('/telegram/webhook', [
            'update_id' => 501,
            'poll_answer' => [
                'poll_id' => 'poll-1',
                'user' => ['id' => 1001, 'first_name' => 'Budi'],
                'option_ids' => [0],
            ],
        ], $headers)->assertOk();

        $message = IncomingMessage::query()->firstOrFail();
        $this->assertSame('other', $message->update_type);
        $this->assertSame('other', $message->update_kind);
        $this->assertSame(1001, $message->telegram_id);
        $this->assertNull($message->raw_text);
    }

    public function test_poll_command_refuses_to_run_when_mode_is_webhook(): void
    {
        config(['telegram.mode' => 'webhook']);

        $this->artisan('telegram:poll', ['--once' => true])
            ->assertFailed()
            ->expectsOutputToContain('bukan polling');
    }

    public function test_poll_once_intakes_updates_and_persists_offset_even_for_unregistered_updates(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        config([
            'telegram.mode' => 'polling',
            'services.telegram.bot_token' => '123456:TEST-TOKEN-NOT-REAL',
        ]);

        $history = [];
        $mock = new MockHandler([
            $this->updatesResponse([
                $this->textUpdate(600, 1001, 'Lewat polling'),
                $this->textUpdate(601, 9999, 'Tidak terdaftar'),
            ]),
            $this->updatesResponse([]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $bot = new Nutgram('123456:TEST-TOKEN-NOT-REAL', new Configuration(clientOptions: ['handler' => $stack]));
        $this->app->instance(Nutgram::class, $bot);

        $this->artisan('telegram:poll', ['--once' => true, '--timeout' => 0])->assertSuccessful();

        $this->assertDatabaseCount('pesan_masuk', 1);
        $this->assertDatabaseHas('pesan_masuk', ['update_id' => 600, 'telegram_id' => 1001]);
        $this->assertDatabaseHas('unregistered_sender_logs', ['telegram_id' => 9999]);

        $this->assertSame(602, $this->storedOffset());

        $this->artisan('telegram:poll', ['--once' => true, '--timeout' => 0])->assertSuccessful();

        $this->assertCount(2, $history);
        $firstPayload = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $secondPayload = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('offset', $firstPayload);
        $this->assertSame(602, $secondPayload['offset']);
        $this->assertSame(602, $this->storedOffset());
    }

    public function test_intake_returns_null_for_invalid_update_without_update_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(UpdateIntake::class)->handle(['message' => []]);
    }

    private function registerUser(int $telegramId, bool $revoked = false): void
    {
        TelegramUser::create([
            'telegram_id' => $telegramId,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => $revoked ? now('UTC') : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function textUpdate(int $updateId, int $telegramId, string $text): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'Pengirim'],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => $text,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $updates
     */
    private function updatesResponse(array $updates): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'ok' => true,
            'result' => $updates,
        ], JSON_THROW_ON_ERROR));
    }

    private function storedOffset(): ?int
    {
        $raw = DB::table('settings')->where('key', 'telegram.poll_offset')->value('value');

        if ($raw === null) {
            return null;
        }

        $value = json_decode((string) $raw, true);

        return is_int($value) ? $value : null;
    }
}
