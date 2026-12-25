<?php

namespace Tests\Feature\Gate;

use App\Services\Gate\GateSummaryFormatter;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Support\Wib;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GateToolingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_summary_formatter_lists_bubbles_roles_wib_time_and_ambiguity(): void
    {
        $conversation = (new ConversationHeaderParser)->parse(
            "[12/12, 20:43] Pak Teknisi Fiktif: Siap datang\n[12/12, 20:45] Bu Fiktif: Terima kasih",
            new HeaderContext(
                receivedAt: Wib::parse('2026-12-24 08:00:00'),
                technicianNames: ['Pak Teknisi Fiktif'],
            ),
        );

        $text = (new GateSummaryFormatter)->format($conversation);

        $this->assertStringContainsString('2 gelembung', $text);
        $this->assertStringContainsString('Peringatan: date_order', $text);
        $this->assertStringContainsString('2026-12-12 20:43 WIB | teknisi', $text);
        $this->assertStringContainsString('2026-12-12 20:45 WIB | klien', $text);
    }

    public function test_gate_purge_clears_raw_text_older_than_seven_days_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $oldId = DB::table('pesan_masuk')->insertGetId([
            'update_id' => 1,
            'update_type' => 'message',
            'telegram_id' => 1001,
            'raw_text' => 'pesan lama',
            'status' => 'menunggu',
            'received_at' => Carbon::parse('2026-12-17 09:59:59', 'UTC'),
        ]);

        $boundaryId = DB::table('pesan_masuk')->insertGetId([
            'update_id' => 2,
            'update_type' => 'message',
            'telegram_id' => 1001,
            'raw_text' => 'pesan baru',
            'status' => 'menunggu',
            'received_at' => Carbon::parse('2026-12-17 10:00:00', 'UTC'),
        ]);

        $this->artisan('gate:purge')->assertSuccessful();

        $this->assertNull(DB::table('pesan_masuk')->where('id', $oldId)->value('raw_text'));
        $this->assertSame('pesan baru', DB::table('pesan_masuk')->where('id', $boundaryId)->value('raw_text'));
    }
}
