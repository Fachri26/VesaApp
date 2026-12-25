<?php

namespace Tests\Feature\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RetentionTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
        Carbon::setTestNow($this->base);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_seven_days_clears_processed_raw_text_but_holds_failed_rows(): void
    {
        $selesai = $this->createMessage('selesai', [
            'processed_at' => $this->base,
            'raw_text' => 'pesan selesai',
            'callback_data' => 'c:1:ya',
            'update_type' => 'callback_query',
        ]);
        $gagal = $this->createMessage('gagal', [
            'received_at' => $this->base,
            'raw_text' => 'pesan gagal',
            'callback_data' => 'c:2:tidak',
            'last_error' => 'invalid_output',
            'update_type' => 'callback_query',
        ]);
        $menunggu = $this->createMessage('menunggu', [
            'received_at' => $this->base,
            'raw_text' => 'masih antre',
        ]);
        $diproses = $this->createMessage('diproses', [
            'received_at' => $this->base,
            'raw_text' => 'sedang diproses',
            'lease_until' => $this->base->addMinutes(2),
        ]);

        $this->travelTo($this->base->addDays(7));
        $this->artisan('retention:prune')->assertSuccessful();

        $selesaiRow = DB::table('pesan_masuk')->where('id', $selesai)->first();
        $this->assertNull($selesaiRow->raw_text);
        $this->assertNull($selesaiRow->callback_data);

        $gagalRow = DB::table('pesan_masuk')->where('id', $gagal)->first();
        $this->assertSame('pesan gagal', $gagalRow->raw_text);
        $this->assertSame('c:2:tidak', $gagalRow->callback_data);

        $this->assertSame('masih antre', DB::table('pesan_masuk')->where('id', $menunggu)->value('raw_text'));
        $this->assertSame('sedang diproses', DB::table('pesan_masuk')->where('id', $diproses)->value('raw_text'));

        $this->artisan('retention:prune')
            ->expectsOutputToContain('"raw_text_selesai":0')
            ->assertSuccessful();
    }

    public function test_ten_days_holds_failed_rows_but_ignored_rows_are_cleared_immediately(): void
    {
        $gagal = $this->createMessage('gagal', [
            'received_at' => $this->base,
            'raw_text' => 'pesan gagal',
            'last_error' => 'invalid_output',
        ]);

        $this->travelTo($this->base->addDays(9));
        $dilewati = $this->createMessage('dilewati', [
            'received_at' => $this->base->addDays(9),
            'raw_text' => 'diabaikan admin',
            'callback_data' => 'c:3:abaikan',
            'update_type' => 'callback_query',
        ]);

        $this->travelTo($this->base->addDays(10));
        $this->artisan('retention:prune')->assertSuccessful();

        $gagalRow = DB::table('pesan_masuk')->where('id', $gagal)->first();
        $this->assertSame('pesan gagal', $gagalRow->raw_text);
        $this->assertSame('invalid_output', $gagalRow->last_error);

        $dilewatiRow = DB::table('pesan_masuk')->where('id', $dilewati)->first();
        $this->assertNull($dilewatiRow->raw_text);
        $this->assertNull($dilewatiRow->callback_data);
    }

    public function test_masked_text_is_cleared_fourteen_days_after_each_parse_result_created_at(): void
    {
        $messageId = $this->createMessage('selesai', [
            'processed_at' => $this->base,
            'raw_text' => null,
        ]);

        $oldParse = $this->createParseResult($messageId, $this->base, 'tersamar lama');
        $reprocessParse = $this->createParseResult($messageId, $this->base->addDays(8), 'tersamar proses ulang');

        $this->travelTo($this->base->addDays(14));
        $this->artisan('retention:prune')->assertSuccessful();

        $this->assertNull(DB::table('parse_results')->where('id', $oldParse)->value('masked_text'));
        $this->assertSame('tersamar proses ulang', DB::table('parse_results')->where('id', $reprocessParse)->value('masked_text'));
        $this->assertDatabaseCount('parse_results', 2);

        $this->travelTo($this->base->addDays(22));
        $this->artisan('retention:prune')->assertSuccessful();

        $this->assertNull(DB::table('parse_results')->where('id', $reprocessParse)->value('masked_text'));
        $this->assertDatabaseCount('parse_results', 2);
    }

    public function test_thirty_days_expires_failed_rows_and_unregistered_logs_idempotently(): void
    {
        $gagal = $this->createMessage('gagal', [
            'received_at' => $this->base,
            'raw_text' => 'pesan gagal',
            'callback_data' => 'c:4:abaikan',
            'last_error' => 'ai_timeout',
            'update_type' => 'callback_query',
        ]);
        $menunggu = $this->createMessage('menunggu', [
            'received_at' => $this->base,
            'raw_text' => 'belum diproses',
        ]);

        $logId = DB::table('unregistered_sender_logs')->insertGetId([
            'telegram_id' => 9999,
            'received_at' => $this->base,
            'expires_at' => $this->base->addDays(30),
        ]);

        $this->travelTo($this->base->addDays(30)->addSecond());
        $this->artisan('retention:prune')->assertSuccessful();

        $gagalRow = DB::table('pesan_masuk')->where('id', $gagal)->first();
        $this->assertNull($gagalRow->raw_text);
        $this->assertNull($gagalRow->callback_data);
        $this->assertSame('kedaluwarsa_retensi', $gagalRow->last_error);
        $this->assertSame('belum diproses', DB::table('pesan_masuk')->where('id', $menunggu)->value('raw_text'));
        $this->assertDatabaseMissing('unregistered_sender_logs', ['id' => $logId]);

        $this->artisan('retention:prune')
            ->expectsOutputToContain('"gagal_kedaluwarsa":0')
            ->expectsOutputToContain('"unregistered_deleted":0')
            ->assertSuccessful();

        $this->assertSame('kedaluwarsa_retensi', DB::table('pesan_masuk')->where('id', $gagal)->value('last_error'));
    }

    public function test_twelve_months_deletes_parse_results_without_losing_entry_versions(): void
    {
        $messageId = $this->createMessage('selesai', [
            'processed_at' => $this->base,
            'raw_text' => null,
        ]);
        $parseId = $this->createParseResult($messageId, $this->base, 'tersamar');

        $versionId = DB::table('entry_versions')->insertGetId([
            'entry_type' => 'schedule',
            'entry_id' => 1,
            'version' => 1,
            'parse_result_id' => $parseId,
            'data' => json_encode(['entry' => 'uji'], JSON_THROW_ON_ERROR),
            'source' => 'bot',
            'created_at' => $this->base,
        ]);

        $this->travelTo($this->base->addMonths(12)->addDay());
        $this->artisan('retention:prune')->assertSuccessful();

        $this->assertDatabaseMissing('parse_results', ['id' => $parseId]);
        $version = DB::table('entry_versions')->where('id', $versionId)->first();
        $this->assertNotNull($version);
        $this->assertNull($version->parse_result_id);
    }

    public function test_command_is_scheduled_daily_in_jakarta_timezone(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('retention:prune')
            ->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createMessage(string $status, array $overrides = []): int
    {
        static $updateId = 1000;
        $updateId++;

        return (int) DB::table('pesan_masuk')->insertGetId(array_merge([
            'update_id' => $updateId,
            'update_type' => 'message',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'status' => $status,
            'attempts' => 0,
            'available_at' => $this->base,
            'received_at' => $this->base,
        ], $overrides));
    }

    private function createParseResult(int $messageId, CarbonImmutable $createdAt, string $maskedText): int
    {
        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => $maskedText,
            'confidence' => 0.9,
            'created_at' => $createdAt,
        ]);
    }
}
