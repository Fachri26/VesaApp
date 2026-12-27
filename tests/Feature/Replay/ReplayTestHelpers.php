<?php

namespace Tests\Feature\Replay;

use App\Enums\EntryType;
use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Conflicts\Detection\ContentHash;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\AiParseResult;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Replay\ReplayPreview;
use App\Services\Replay\ReplayService;
use App\Services\Settings\SettingsRepository;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\MessageProcessor;
use Carbon\CarbonImmutable;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

trait ReplayTestHelpers
{
    protected function prepareReplayEnvironment(): void
    {
        Queue::fake();
        $this->withoutVite();
        $this->seed(ExpenseCategorySeeder::class);
        app(SettingsRepository::class)->seedDefaults();

        DB::table('settings')->updateOrInsert(
            ['key' => 'parser.technician_names'],
            ['value' => json_encode(['Teknisi'], JSON_THROW_ON_ERROR)],
        );

        $this->freezeAt('2026-12-24 10:00:00');
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: Schedule, 1: IncomingMessage}
     */
    protected function createScheduleViaMessage(
        string $raw,
        array $entry,
        int $messageId = 101,
        ?string $hash = null,
    ): array {
        $hash ??= $this->hashFor($raw);
        $this->bindAi([$raw => $entry]);
        $message = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => $messageId,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($message);
        $schedule = Schedule::query()->orderByDesc('id')->firstOrFail();

        return [$schedule, $message->fresh()];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: Expense, 1: IncomingMessage}
     */
    protected function createExpenseViaMessage(
        string $raw,
        array $entry,
        int $messageId = 201,
        ?string $hash = null,
    ): array {
        $hash ??= $this->hashFor($raw);
        $this->bindAi([$raw => $entry]);
        $message = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => $messageId,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($message);
        $expense = Expense::query()->orderByDesc('id')->firstOrFail();

        return [$expense, $message->fresh()];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    protected function previewSchedule(
        Schedule $schedule,
        string $raw,
        array $entry,
        string $actor = 'admin@contoh.test',
    ): ReplayPreview {
        $this->bindAi([$raw => $entry]);

        return app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, $actor);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function failedMessage(string $raw, array $overrides = []): IncomingMessage
    {
        return $this->incoming(array_merge([
            'status' => 'gagal',
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
            'attempts' => 3,
            'last_error' => 'header_tidak_valid',
            'message_id' => 700,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ], $overrides));
    }

    protected function freezeAt(string $wib): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($wib, 'Asia/Jakarta'));
    }

    protected function unfreeze(): void
    {
        Carbon::setTestNow();
    }

    protected function hashFor(string $raw): string
    {
        return ContentHash::hash($raw);
    }

    /**
     * @param  array<string, array<string, mixed>>  $byRawText
     */
    protected function bindAi(array $byRawText): void
    {
        $technicians = ['Teknisi'];
        $clients = DB::table('clients')
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->get(['id', 'name', 'address']);

        $knownClients = [];
        $addresses = [];

        foreach ($clients as $client) {
            $knownClients[(int) $client->id] = (string) $client->name;

            if (is_string($client->address) && trim($client->address) !== '') {
                $addresses[] = trim($client->address);
            }
        }

        $responses = [];
        $headers = app(ConversationHeaderParser::class);
        $masker = app(Masker::class);

        foreach ($byRawText as $raw => $entry) {
            $conversation = $headers->parse(
                $raw,
                new HeaderContext(CarbonImmutable::now('UTC'), $technicians),
            );
            $masked = $masker->maskForAi(
                $conversation,
                new MaskContext($knownClients, array_values(array_unique($addresses)), $technicians),
            );
            $responses[FakeAiParser::keyFor($masked)] = ['entries' => [$entry]];
        }

        $this->app->instance(
            AiParser::class,
            new FakeAiParser(app(ParseResultSchema::class), $responses),
        );
        $this->flushRouteControllers();
    }

    protected function bindUnavailableAi(): void
    {
        $this->app->instance(AiParser::class, new class implements AiParser
        {
            public function parse(AiParseRequest $request): AiParseResult
            {
                throw new AiUnavailableException;
            }
        });
        $this->flushRouteControllers();
    }

    protected function flushRouteControllers(): void
    {
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function aiEntry(string $jenis, array $overrides = []): array
    {
        $schema = app(ParseResultSchema::class);
        $entry = $schema->emptyEntry($jenis);
        $entry['keyakinan'] = [
            'jenis' => 0.95,
            'klien' => 0.9,
            'tanggal' => 0.8,
            'waktu' => 0.0,
            'nominal' => 0.95,
            'kategori' => 0.9,
            'keseluruhan' => 0.9,
        ];

        return array_replace_recursive($entry, $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function scheduleEntry(array $overrides = []): array
    {
        return $this->aiEntry('jadwal', array_replace_recursive([
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
            'masalah' => 'servis laptop',
            'pekerjaan' => 'laptop_komputer',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function expenseEntry(array $overrides = []): array
    {
        return $this->aiEntry('pengeluaran', $overrides);
    }

    protected function client(string $name = 'Bu X'): Client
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

    protected function process(IncomingMessage $message): void
    {
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (930000 + $sequence);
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
            'available_at' => now('UTC')->subMinute()->format('Y-m-d H:i:sP'),
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ], $overrides);

        $id = DB::table('pesan_masuk')->insertGetId($data);

        return IncomingMessage::query()->findOrFail($id);
    }

    protected function runCallback(string $data, int $messageId = 600, int $telegramId = 1001): IncomingMessage
    {
        $callback = $this->incoming([
            'telegram_id' => $telegramId,
            'chat_id' => $telegramId,
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => $messageId,
            'callback_data' => $data,
            'callback_query_id' => 'cbq-'.$messageId.'-'.substr(md5($data), 0, 8),
            'raw_text' => null,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);

        (new ProcessCallbackQuery($callback->id))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );

        return $callback;
    }

    /**
     * @return array<string, mixed>
     */
    protected function outboundPayload(string $key): array
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', $key)->first();
        $this->assertNotNull($row, "Outbound {$key} tidak ditemukan.");

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    }

    protected function answerText(int $messageId): ?string
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', "answer:cb:{$messageId}")->first();

        if ($row === null) {
            return null;
        }

        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return $payload['text'] ?? null;
    }

    protected function admin(string $email = 'admin@contoh.test'): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => $email,
            'role' => 'admin',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseResultMeta(int $parseResultId): array
    {
        $raw = DB::table('parse_results')->where('id', $parseResultId)->value('result');
        $decoded = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $raw;

        return is_array($decoded) && is_array($decoded['_replay'] ?? null)
            ? $decoded['_replay']
            : [];
    }

    protected function assertReplayThrows(string $expectedClass, callable $callback, ?string $expectedMessage = null): \Throwable
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expectedClass, $exception);

            if ($expectedMessage !== null) {
                $this->assertSame($expectedMessage, $exception->getMessage());
            }

            return $exception;
        }

        $this->fail("Diharapkan {$expectedClass} dilempar.");
    }
}
