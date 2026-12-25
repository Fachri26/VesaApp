<?php

namespace Tests\Feature\Acceptance\F1;

use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\DecisionEngine;
use App\Services\Parser\Decision\ParsedEntry;
use App\Services\Parser\Decision\SimilarityDetector;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\MaskedConversation;
use App\Services\Parser\Text\Masker;
use App\Services\Parser\Time\ConversationContext;
use App\Services\Settings\SettingsRepository;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

trait F1AcceptanceHelpers
{
    protected function freezeAt(string $wib): void
    {
        Carbon::setTestNow(Wib::parse($wib));
    }

    protected function unfreeze(): void
    {
        Carbon::setTestNow();
    }

    protected function seedReferenceData(): void
    {
        app(SettingsRepository::class)->seedDefaults();

        foreach ([
            ['name' => 'Bu Contoh', 'type' => 'perorangan'],
            ['name' => 'Pak Andi', 'type' => 'perorangan'],
            ['name' => 'CV Maju', 'type' => 'instansi'],
            ['name' => 'Pak Budi', 'type' => 'perorangan'],
            ['name' => 'Bu Sari', 'type' => 'perorangan'],
        ] as $client) {
            if (! DB::table('clients')->where('name', $client['name'])->exists()) {
                DB::table('clients')->insert([
                    'type' => $client['type'],
                    'name' => $client['name'],
                    'address' => 'Jl. Melati No. 7',
                    'default_due_days' => 7,
                ]);
            }
        }

        $fixture = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/prayer/jakarta_2026_2027.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $rows = [];

        foreach ($fixture as $date => $times) {
            foreach ($times as $name => $hhmm) {
                $at = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$hhmm, 'Asia/Jakarta')
                    ->setTimezone('UTC')
                    ->format('Y-m-d H:i:sP');
                $rows[] = ['date' => $date, 'name' => $name, 'at' => $at];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('prayer_times')->insertOrIgnore($chunk);
        }
    }

    protected function client(string $name, string $type = 'perorangan'): Client
    {
        return Client::query()->create([
            'type' => $type,
            'name' => $name,
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);
    }

    protected function registerUser(int $telegramId): void
    {
        TelegramUser::create([
            'telegram_id' => $telegramId,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function aiEntry(string $jenis, array $overrides = []): array
    {
        $schema = app(ParseResultSchema::class);
        $entry = $schema->emptyEntry($jenis);
        $entry['keyakinan']['jenis'] = 0.95;
        $entry['keyakinan']['keseluruhan'] = 0.9;

        return array_replace_recursive($entry, $overrides);
    }

    /**
     * Menjalankan alur F1 secara offline: header -> masker -> AI palsu -> mesin keputusan.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array{decision: Decision, masked: MaskedConversation}
     */
    protected function decide(
        string $raw,
        array $entries,
        string $receivedAtWib,
        array $technicianNames = ['Teknisi'],
        ?SimilarityDetector $detector = null,
    ): array {
        $receivedAt = Wib::parse($receivedAtWib)->setTimezone('UTC');
        $conversation = app(ConversationHeaderParser::class)->parse(
            $raw,
            new HeaderContext($receivedAt, $technicianNames),
        );
        $masked = app(Masker::class)->maskForAi($conversation, new MaskContext);
        $fake = new FakeAiParser(app(ParseResultSchema::class), [
            FakeAiParser::keyFor($masked) => ['entries' => $entries],
        ]);
        $result = $fake->parse(new AiParseRequest(
            $masked,
            Wib::fromUtc($receivedAt)->startOfDay(),
        ));
        $parsed = ParsedEntry::fromAiParseResult($result, $masked->placeholders);
        $ctx = ConversationContext::fromConversation($conversation, $receivedAt);

        if ($detector !== null) {
            $ctx = new ConversationContext(
                $ctx->bubbleDatesWib,
                $ctx->receivedAtWib,
                $ctx->todayWib,
                $ctx->hasHeader,
                $ctx->bubbleRoles,
                $detector,
            );
        }

        return [
            'decision' => app(DecisionEngine::class)->decide($parsed, $ctx),
            'masked' => $masked,
        ];
    }

    protected function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (950000 + $sequence);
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

    protected function parseResult(int $messageId): int
    {
        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now('UTC'),
        ]);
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

    /**
     * @return array<string, mixed>
     */
    protected function textUpdate(int $updateId, int $telegramId, string $text): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $telegramId, 'first_name' => 'Budi'],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => $text,
            ],
        ];
    }
}
