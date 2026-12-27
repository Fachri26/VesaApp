<?php

namespace Tests\Acceptance;

use App\Jobs\SendOutboundMessage;
use App\Models\Expense;
use App\Models\Schedule;
use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Messaging\Exceptions\RateLimitedException;
use App\Services\Telegram\ConfirmationService;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class OutboxAcceptanceTest extends AcceptanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET TIME ZONE 'UTC'");
    }

    public function test_kegagalan_kirim_setelah_commit_tidak_membatalkan_atau_menggandakan_entri_dan_dicoba_ulang_sesuai_retry_after(): void
    {
        $this->activeTelegramUser(1001);
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $channel->failWith[] = new RateLimitedException(5);

        $today = Wib::now()->format('d/m');
        $raw = "[{$today}, 09:00] Teknisi: beli ram 250rb buat Bu Contoh";
        [$expense, $message] = $this->createExpenseViaMessage($raw, $this->buContohExpenseEntry(), 201);

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame('selesai', $message->status->value);
        $this->assertCount(1, $channel->calls);

        $outbound = DB::table('outbound_messages')->orderByDesc('id')->first();
        $this->assertNotNull($outbound);
        $this->assertSame('menunggu', $outbound->status);
        $this->assertSame('rate_limited', $outbound->last_error);
        $this->assertSame(1, (int) $outbound->attempts);
        $this->assertNull($outbound->sent_at);

        $available = CarbonImmutable::parse((string) $outbound->available_at)->utc();
        $updated = CarbonImmutable::parse((string) $outbound->updated_at)->utc();
        $this->assertSame(5, $available->getTimestamp() - $updated->getTimestamp());

        app()->call([new SendOutboundMessage((int) $outbound->id), 'handle']);

        $outbound = DB::table('outbound_messages')->where('id', $outbound->id)->first();
        $this->assertSame('menunggu', $outbound->status);
        $this->assertSame(1, (int) $outbound->attempts);
        $this->assertCount(1, $channel->calls);
        $this->assertSame(1, Expense::query()->count());
        $this->assertSame($expense->id, Expense::query()->firstOrFail()->id);

        DB::table('outbound_messages')
            ->where('id', $outbound->id)
            ->update(['available_at' => DB::raw("now() - interval '1 second'")]);

        app()->call([new SendOutboundMessage((int) $outbound->id), 'handle']);

        $outbound = DB::table('outbound_messages')->where('id', $outbound->id)->first();
        $this->assertSame('terkirim', $outbound->status);
        $this->assertSame(2, (int) $outbound->attempts);
        $this->assertNull($outbound->last_error);
        $this->assertNotNull($outbound->sent_at);
        $this->assertCount(2, $channel->calls);
        $this->assertSame(1, Expense::query()->count());
        $this->assertSame(1, DB::table('outbound_messages')->count());
    }

    public function test_kegagalan_permanen_403_menandai_gagal_tanpa_retry(): void
    {
        $this->activeTelegramUser(1001);
        $channel = $this->bindChannel();
        $this->flushRouteControllers();
        $channel->failWith[] = new BotBlockedException;

        $today = Wib::now()->format('d/m');
        $raw = "[{$today}, 09:00] Teknisi: beli ram 250rb buat Bu Contoh";
        [$expense, $message] = $this->createExpenseViaMessage($raw, $this->buContohExpenseEntry(), 202);

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame('selesai', $message->status->value);
        $this->assertCount(1, $channel->calls);

        $outbound = DB::table('outbound_messages')->orderByDesc('id')->first();
        $this->assertNotNull($outbound);
        $this->assertSame('gagal', $outbound->status);
        $this->assertSame('bot_blocked', $outbound->last_error);
        $this->assertSame(1, (int) $outbound->attempts);
        $this->assertNull($outbound->sent_at);

        app()->call([new SendOutboundMessage((int) $outbound->id), 'handle']);

        $outbound = DB::table('outbound_messages')->where('id', $outbound->id)->first();
        $this->assertSame('gagal', $outbound->status);
        $this->assertSame('bot_blocked', $outbound->last_error);
        $this->assertSame(1, (int) $outbound->attempts);
        $this->assertCount(1, $channel->calls);
        $this->assertSame(1, DB::table('outbound_messages')->count());
        $this->assertSame(1, Expense::query()->count());
        $this->assertFalse(Expense::withTrashed()->findOrFail($expense->id)->trashed());
    }

    public function test_callback_c_hanya_untuk_konfirmasi_menunggu(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->activeTelegramUser(1002);

        $scheduleRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh '.str_repeat('a', 4000);
        $pending1 = $this->openLongMessageConfirmation($scheduleRaw, $this->buContohScheduleEntry(), 961001, 801);

        $first = $this->runCallback("c:{$pending1->id}:ya", 811, 1001);
        $this->assertSame('dijawab', $this->pendingState((int) $pending1->id));
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame('Konfirmasi disimpan.', $this->answerText($first->id));

        $repeat = $this->runCallback("c:{$pending1->id}:ya", 812, 1001);
        $this->assertSame('dijawab', $this->pendingState((int) $pending1->id));
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($repeat->id));

        $expenseRaw = '[27/12, 09:00] Teknisi: beli ram 250rb buat Bu Contoh '.str_repeat('b', 4000);
        $pending2 = $this->openLongMessageConfirmation($expenseRaw, $this->buContohExpenseEntry(), 961002, 802);

        $this->runCallback("c:{$pending2->id}:batal", 813, 1001);
        $this->assertSame('ditolak', $this->pendingState((int) $pending2->id));
        $this->assertSame(0, Expense::query()->count());

        $afterReject = $this->runCallback("c:{$pending2->id}:ya", 814, 1001);
        $this->assertSame('ditolak', $this->pendingState((int) $pending2->id));
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($afterReject->id));

        $pending3Raw = '[27/12, 09:00] Teknisi: beli ram 250rb buat Bu Contoh '.str_repeat('c', 4000);
        $pending3 = $this->openLongMessageConfirmation($pending3Raw, $this->buContohExpenseEntry(), 961003, 803);

        $forbidden = $this->runCallback("c:{$pending3->id}:ya", 815, 1002);
        $this->assertSame('menunggu', $this->pendingState((int) $pending3->id));
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame('Tombol ini bukan milik Anda.', $this->answerText($forbidden->id));

        $this->freezeWib('2026-12-27 21:00:01');
        $expired = $this->runCallback("c:{$pending3->id}:ya", 816, 1001);
        $this->assertSame('kedaluwarsa', $this->pendingState((int) $pending3->id));
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($expired->id));
        $this->assertSame(1, Schedule::query()->count());
    }

    public function test_tombol_pasca_simpan_j_dan_p_tetap_bekerja_setelah_konfirmasi_selesai_serta_menolak_versi_lama_dan_pemilik_lain(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->activeTelegramUser(1002);

        $scheduleRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh '.str_repeat('d', 4000);
        $schedulePending = $this->openLongMessageConfirmation($scheduleRaw, $this->buContohScheduleEntry(), 962001, 821);
        $this->runCallback("c:{$schedulePending->id}:ya", 831, 1001);
        $this->assertSame('dijawab', $this->pendingState((int) $schedulePending->id));

        $schedule = Schedule::query()->latest('id')->firstOrFail();
        $scheduleReply = DB::table('outbound_messages')
            ->where('idempotency_key', 'entry:962001:reply')
            ->firstOrFail();
        $schedulePayload = json_decode((string) $scheduleReply->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString((string) $schedule->code, (string) ($schedulePayload['text'] ?? ''));
        $this->assertTrue($this->payloadHasCallback($schedulePayload, "j:{$schedule->id}:"));
        DB::table('outbound_messages')->where('id', $scheduleReply->id)->update(['telegram_message_id' => 9001]);

        $otherSchedule = $this->runCallback("j:{$schedule->id}:ubah:1", 9001, 1002);
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($otherSchedule->id));
        $this->assertSame(1, (int) $schedule->fresh()->version);
        $this->assertSame('terjadwal', $schedule->fresh()->status->value);

        $complete = $this->runCallback("j:{$schedule->id}:selesai:1", 9001, 1001);
        $this->assertSame('Jadwal ditandai selesai.', $this->answerText($complete->id));
        $schedule->refresh();
        $this->assertSame('selesai', $schedule->status->value);
        $this->assertSame(2, (int) $schedule->version);
        $this->assertSame('2026-12-27', $schedule->completed_on?->toDateString());

        $oldSchedule = $this->runCallback("j:{$schedule->id}:batal:1", 9001, 1001);
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($oldSchedule->id));
        $schedule->refresh();
        $this->assertSame('selesai', $schedule->status->value);
        $this->assertSame(2, (int) $schedule->version);
        $this->assertFalse($schedule->trashed());

        $expenseRaw = '[27/12, 09:00] Teknisi: beli ram 250rb buat Bu Contoh '.str_repeat('e', 4000);
        $expensePending = $this->openLongMessageConfirmation($expenseRaw, $this->buContohExpenseEntry(), 962002, 822);
        $this->runCallback("c:{$expensePending->id}:ya", 832, 1001);
        $this->assertSame('dijawab', $this->pendingState((int) $expensePending->id));

        $expense = Expense::query()->latest('id')->firstOrFail();
        $expenseReply = DB::table('outbound_messages')
            ->where('idempotency_key', 'entry:962002:reply')
            ->firstOrFail();
        $expensePayload = json_decode((string) $expenseReply->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString((string) $expense->code, (string) ($expensePayload['text'] ?? ''));
        $this->assertTrue($this->payloadHasCallback($expensePayload, "p:{$expense->id}:"));
        DB::table('outbound_messages')->where('id', $expenseReply->id)->update(['telegram_message_id' => 9002]);

        $otherExpense = $this->runCallback("p:{$expense->id}:batal:1", 9002, 1002);
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($otherExpense->id));
        $this->assertFalse(Expense::withTrashed()->findOrFail($expense->id)->trashed());
        $this->assertSame(1, (int) $expense->fresh()->version);

        $cancel = $this->runCallback("p:{$expense->id}:batal:1", 9002, 1001);
        $this->assertSame('Pengeluaran dibatalkan.', $this->answerText($cancel->id));
        $this->assertTrue(Expense::withTrashed()->findOrFail($expense->id)->trashed());
        $this->assertSame(2, (int) $expense->fresh()->version);

        $oldExpense = $this->runCallback("p:{$expense->id}:ubah:1", 9002, 1001);
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($oldExpense->id));
        $this->assertSame(2, (int) $expense->fresh()->version);
        $this->assertSame(0, DB::table('outbound_messages')->where('idempotency_key', 'cb:ubah:'.$oldExpense->id)->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function buContohExpenseEntry(): array
    {
        return $this->expenseEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            'kategori' => 'sparepart',
            'nama_barang' => 'RAM uji',
            'status_bayar' => 'sudah',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buContohScheduleEntry(): array
    {
        return $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function openLongMessageConfirmation(string $raw, array $entry, int $updateId, int $messageId): object
    {
        $this->bindAi([$raw => $entry]);
        $message = $this->incoming([
            'update_id' => $updateId,
            'message_id' => $messageId,
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
        ]);
        $this->process($message);

        $pending = DB::table('pending_confirmations')->orderByDesc('id')->first();
        $this->assertNotNull($pending);
        $this->assertSame('menunggu', $pending->state);

        return $pending;
    }

    private function pendingState(int $pendingId): string
    {
        return (string) DB::table('pending_confirmations')->where('id', $pendingId)->value('state');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasCallback(array $payload, string $prefix): bool
    {
        $buttons = collect($payload['buttons'] ?? [])->flatten(1);

        return $buttons->contains(
            static fn (array $button): bool => str_starts_with((string) ($button['callback_data'] ?? ''), $prefix),
        );
    }
}
