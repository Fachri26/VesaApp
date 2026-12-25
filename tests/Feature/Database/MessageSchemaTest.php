<?php

namespace Tests\Feature\Database;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Enums\MessageStatus;
use App\Models\ConflictCase;
use App\Models\EntryVersion;
use App\Models\IncomingMessage;
use App\Models\OutboundMessage;
use App\Models\ParseResult;
use App\Models\PendingConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertsDatabaseRejections;
use Tests\TestCase;

class MessageSchemaTest extends TestCase
{
    use AssertsDatabaseRejections, RefreshDatabase;

    public function test_pesan_masuk_update_id_is_unique(): void
    {
        IncomingMessage::create([
            'update_id' => 900001,
            'telegram_id' => 1001,
            'update_type' => 'message',
            'raw_text' => 'pesan uji',
            'status' => 'menunggu',
        ]);

        $this->assertSame(MessageStatus::Menunggu, IncomingMessage::firstOrFail()->status);

        $this->assertDatabaseRejects(fn () => IncomingMessage::create([
            'update_id' => 900001,
            'telegram_id' => 1001,
            'update_type' => 'message',
            'raw_text' => 'duplikat',
            'status' => 'menunggu',
        ]), '23505');
    }

    public function test_pesan_masuk_checks_callback_length_and_enum(): void
    {
        $this->assertDatabaseRejects(fn () => DB::table('pesan_masuk')->insert([
            'update_id' => 900002,
            'telegram_id' => 1001,
            'update_type' => 'callback_query',
            'callback_data' => str_repeat('a', 65),
            'status' => 'menunggu',
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('pesan_masuk')->insert([
            'update_id' => 900003,
            'telegram_id' => 1001,
            'update_type' => 'edited_message',
            'status' => 'menunggu',
        ]), '23514');
    }

    public function test_parse_results_allows_many_per_message_and_validates_confidence(): void
    {
        $message = $this->createMessage(900010);

        ParseResult::create([
            'message_id' => $message->id,
            'result' => ['entries' => []],
            'masked_text' => 'teks samar',
            'confidence' => 0.75,
        ]);

        ParseResult::create([
            'message_id' => $message->id,
            'result' => ['entries' => []],
            'confidence' => 0.5,
        ]);

        $this->assertSame(2, ParseResult::query()->where('message_id', $message->id)->count());

        $this->assertDatabaseRejects(fn () => DB::table('parse_results')->insert([
            'message_id' => $message->id,
            'result' => json_encode([]),
            'confidence' => 1.5,
        ]), '23514');
    }

    public function test_pending_confirmations_only_one_waiting_per_telegram(): void
    {
        $message = $this->createMessage(900020);
        $parse = ParseResult::create([
            'message_id' => $message->id,
            'result' => ['entries' => []],
            'confidence' => 0.9,
        ]);

        $base = [
            'telegram_id' => 2001,
            'chat_id' => 2001,
            'bot_message_id' => 10,
            'pesan_masuk_id' => $message->id,
            'parse_result_id' => $parse->id,
            'payload' => [],
            'state' => 'menunggu',
            'expires_at' => now('UTC')->addHours(12),
        ];

        $first = PendingConfirmation::create($base);

        $this->assertDatabaseRejects(fn () => PendingConfirmation::create(array_merge($base, [
            'bot_message_id' => 11,
        ])), '23505');

        $first->update(['state' => 'kedaluwarsa', 'closed_at' => now('UTC')]);
        PendingConfirmation::create(array_merge($base, ['bot_message_id' => 12]));

        $this->assertSame(2, PendingConfirmation::query()->where('telegram_id', 2001)->count());

        $secondTelegram = PendingConfirmation::create(array_merge($base, [
            'telegram_id' => 2002,
            'chat_id' => 2002,
            'bot_message_id' => 20,
        ]));
        $secondTelegram->update(['state' => 'ditolak', 'closed_at' => now('UTC')]);

        PendingConfirmation::create(array_merge($base, [
            'telegram_id' => 2002,
            'chat_id' => 2002,
            'bot_message_id' => 21,
        ]));

        $this->assertSame(2, PendingConfirmation::query()->where('telegram_id', 2002)->count());
    }

    public function test_pending_confirmations_rejects_unknown_state(): void
    {
        $message = $this->createMessage(900030);
        $parse = ParseResult::create([
            'message_id' => $message->id,
            'result' => ['entries' => []],
            'confidence' => 0.9,
        ]);

        $this->assertDatabaseRejects(fn () => DB::table('pending_confirmations')->insert([
            'telegram_id' => 2003,
            'chat_id' => 2003,
            'bot_message_id' => 30,
            'pesan_masuk_id' => $message->id,
            'parse_result_id' => $parse->id,
            'payload' => '{}',
            'state' => 'dibatalkan',
            'expires_at' => now('UTC')->addHours(12),
        ]), '23514');
    }

    public function test_conflict_cases_kind_enum_and_resolution_fields(): void
    {
        $case = ConflictCase::create([
            'kind' => ConflictKind::K1->value,
            'entry_type' => EntryType::Schedule->value,
            'entry_id' => 1,
            'chosen_option' => 'A',
            'proposed' => ['opsi' => ['A', 'B']],
        ]);

        $this->assertSame(ConflictKind::K1, $case->kind);
        $this->assertSame(EntryType::Schedule, $case->entry_type);

        ConflictCase::create([
            'kind' => 'K12',
            'entry_type' => 'expense',
            'entry_id' => 2,
        ]);

        $this->assertDatabaseRejects(fn () => DB::table('conflict_cases')->insert([
            'kind' => 'K13',
            'entry_type' => 'schedule',
            'entry_id' => 3,
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('conflict_cases')->insert([
            'kind' => 'K1',
            'entry_type' => 'schedule',
            'entry_id' => 4,
            'chosen_option' => 'E',
        ]), '23514');
    }

    public function test_entry_versions_rejects_duplicate_version_tuple(): void
    {
        EntryVersion::create([
            'entry_type' => 'schedule',
            'entry_id' => 10,
            'version' => 1,
            'data' => ['status' => 'terjadwal'],
            'source' => 'bot',
        ]);

        $this->assertSame(EntryType::Schedule, EntryVersion::firstOrFail()->entry_type);

        $this->assertDatabaseRejects(fn () => EntryVersion::create([
            'entry_type' => 'schedule',
            'entry_id' => 10,
            'version' => 1,
            'data' => ['status' => 'tentatif'],
            'source' => 'admin',
        ]), '23505');

        $this->assertDatabaseRejects(fn () => DB::table('entry_versions')->insert([
            'entry_type' => 'schedule',
            'entry_id' => 10,
            'version' => 2,
            'data' => '{}',
            'source' => 'robot',
        ]), '23514');
    }

    public function test_outbound_messages_idempotency_key_is_unique_and_enum_checked(): void
    {
        OutboundMessage::create([
            'idempotency_key' => 'out-1',
            'chat_id' => 1001,
            'kind' => 'teks',
            'payload' => ['text' => 'halo'],
            'status' => 'menunggu',
        ]);

        $this->assertDatabaseRejects(fn () => OutboundMessage::create([
            'idempotency_key' => 'out-1',
            'chat_id' => 1001,
            'kind' => 'teks',
            'payload' => ['text' => 'halo lagi'],
            'status' => 'menunggu',
        ]), '23505');

        $this->assertDatabaseRejects(fn () => DB::table('outbound_messages')->insert([
            'idempotency_key' => 'out-2',
            'chat_id' => 1001,
            'kind' => 'foto',
            'status' => 'menunggu',
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('outbound_messages')->insert([
            'idempotency_key' => 'out-3',
            'chat_id' => 1001,
            'kind' => 'teks',
            'status' => 'terkirim',
            'attempts' => -1,
        ]), '23514');
    }

    public function test_unregistered_sender_log_sets_expiry_thirty_days_ahead(): void
    {
        DB::table('unregistered_sender_logs')->insert([
            'telegram_id' => 3001,
        ]);

        $row = DB::table('unregistered_sender_logs')->first();

        $this->assertNotNull($row);
        $this->assertNotNull($row->expires_at);

        $received = new \DateTimeImmutable($row->received_at);
        $expires = new \DateTimeImmutable($row->expires_at);
        $days = ($expires->getTimestamp() - $received->getTimestamp()) / 86400;

        $this->assertEqualsWithDelta(30.0, $days, 0.01);
    }

    private function createMessage(int $updateId): IncomingMessage
    {
        return IncomingMessage::create([
            'update_id' => $updateId,
            'telegram_id' => 1001,
            'update_type' => 'message',
            'raw_text' => 'pesan uji',
            'status' => 'menunggu',
        ]);
    }
}
