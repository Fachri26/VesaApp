<?php

namespace Tests\Acceptance;

use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class ConflictAcceptanceTest extends AcceptanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET TIME ZONE 'UTC'");
    }

    public function test_k1_opsi_default_membuka_kasus_dan_memperbarui_entri_lama_dengan_audit(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $firstRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule] = $this->createScheduleViaMessage($firstRaw, $this->buContohScheduleEntry('jam 10', 'servis laptop'), 101);

        $secondRaw = '[27/12, 09:05] Teknisi: besok jam 11 servis laptop Bu Contoh';
        $this->processEntry($secondRaw, $this->buContohScheduleEntry('jam 11', 'servis baru'), 102);

        $this->assertSame(1, Schedule::query()->count());

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K1', $case->kind);
        $this->assertSame('schedule', $case->entry_type);
        $this->assertSame((int) $schedule->id, (int) $case->entry_id);
        $this->assertNull($case->chosen_option);
        $this->assertNull($case->resolved_at);

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K1', $opened['kind']);
        $this->assertSame('schedule', $opened['entry_type']);
        $this->assertSame((int) $schedule->id, (int) $opened['entry_id']);

        $admin = $this->admin();
        $resolved = app(ConflictCaseService::class)->resolve((int) $case->id, 'A', $admin, 'uji K1');

        $this->assertSame('A', $resolved->chosen_option);
        $this->assertNotNull($resolved->resolved_at);

        $fresh = $schedule->fresh();
        $this->assertSame('2026-12-28 11:00', Wib::fromUtc($fresh->starts_at)->format('Y-m-d H:i'));
        $this->assertSame('servis baru', $fresh->problem);

        $closed = $this->auditRow('conflict_resolved');
        $this->assertSame('K1', $closed['kind']);
        $this->assertSame('A', $closed['chosen_option']);
        $this->assertSame((int) $schedule->id, (int) $closed['entry_id']);
    }

    public function test_k2_entri_hasil_edit_manual_tidak_tertimpa_dan_kasus_tercatat_di_audit(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $firstRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule] = $this->createScheduleViaMessage($firstRaw, $this->buContohScheduleEntry('jam 10', 'servis laptop'), 111);

        $edited = $this->manualEdit($schedule, ['problem' => 'diedit admin']);
        $this->assertSame(2, (int) $edited->version);

        $secondRaw = '[27/12, 09:05] Teknisi: besok jam 11 servis laptop Bu Contoh';
        $message = $this->processEntry($secondRaw, $this->buContohScheduleEntry('jam 11', 'servis baru'), 112);

        $this->assertSame(1, Schedule::query()->count());

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K2', $case->kind);
        $this->assertSame('schedule', $case->entry_type);
        $this->assertSame((int) $schedule->id, (int) $case->entry_id);
        $this->assertNull($case->resolved_at);

        $fresh = $schedule->fresh();
        $this->assertSame('diedit admin', $fresh->problem);
        $this->assertSame('2026-12-28 10:00', Wib::fromUtc($fresh->starts_at)->format('Y-m-d H:i'));
        $this->assertSame(2, (int) $fresh->version);

        $reply = $this->outboundPayload("entry:{$message->update_id}:reply");
        $this->assertStringContainsString('Kasus K2 dibuka', (string) ($reply['text'] ?? ''));

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K2', $opened['kind']);
        $this->assertSame((int) $schedule->id, (int) $opened['entry_id']);
    }

    public function test_k3_menolak_versi_lama_lewat_entry_writer_dan_web(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $raw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule] = $this->createScheduleViaMessage($raw, $this->buContohScheduleEntry('jam 10', 'servis laptop'), 121);

        $writer = app(EntryWriter::class);
        $writer->update($schedule->fresh(), 1, ['problem' => 'versi dua'], 'admin@contoh.test', 'admin');
        $this->assertSame(2, (int) $schedule->fresh()->version);

        try {
            $writer->update($schedule->fresh(), 1, ['problem' => 'versi lama'], 'admin@contoh.test', 'admin');
            $this->fail('Versi lama seharusnya ditolak.');
        } catch (VersionMismatchException $exception) {
            $this->assertSame('Versi entri sudah berubah.', $exception->getMessage());
        }

        $this->assertSame('versi dua', $schedule->fresh()->problem);

        $admin = $this->admin();
        $client = $this->client('Bu Contoh');

        $response = $this->actingAs($admin)->put("/jadwal/{$schedule->id}", [
            'client_id' => (int) $client->id,
            'contact_id' => null,
            'job_type' => 'laptop_komputer',
            'date' => '2026-12-28',
            'start_time' => '10:00',
            'duration_min' => 60,
            'time_exact' => true,
            'window' => null,
            'location' => 'Jl. Melati No. 7',
            'problem' => 'versi web lama',
            'status' => 'terjadwal',
            'reminder_enabled' => true,
            'version' => 1,
        ]);

        $response->assertStatus(409);
        $response->assertSessionHasErrors(['version' => 'Data jadwal sudah berubah. Muat ulang halaman lalu coba lagi.']);
        $this->assertSame('versi dua', $schedule->fresh()->problem);
        $this->assertSame(2, (int) $schedule->fresh()->version);
    }

    public function test_k5_menandai_pasangan_klien_lewat_web_dan_menggabungkan_tanpa_kehilangan_jadwal(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->bindRenderer();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $primary = $this->client('Bu Contoh');
        $duplicate = $this->client('Pak Andi');

        $raw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Pak Andi';
        [$schedule] = $this->createScheduleViaMessage($raw, $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Pak Andi'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
            'masalah' => 'servis laptop',
        ]), 141);

        $this->assertSame((int) $duplicate->id, (int) $schedule->client_id);

        $admin = $this->admin();
        [$duplicateClient, $duplicateContact] = $this->clientWithContact('Pak Andi');
        $this->assertSame((int) $duplicate->id, (int) $duplicateClient->id);

        $draftInvoice = $this->createInvoiceDraft($admin, $duplicateClient, $duplicateContact);
        $finalInvoice = $this->createInvoiceDraft($admin, $duplicateClient, $duplicateContact);
        $this->finalizeInvoice($finalInvoice, $admin);
        $finalInvoice->refresh();

        $this->postPayment($admin, $finalInvoice, ['amount' => '200000'])->assertRedirect();
        $paymentId = (int) DB::table('payments')->orderByDesc('id')->value('id');
        $documentCountBefore = DB::table('documents')->count();
        $paymentCountBefore = DB::table('payments')->count();
        $this->assertSame(2, $documentCountBefore);
        $this->assertSame(1, $paymentCountBefore);

        $response = $this->actingAs($admin)->post("/klien/{$primary->id}/gabung/tandai", [
            'duplicate_id' => (int) $duplicate->id,
        ]);
        $response->assertRedirect();
        $response->assertSessionHas('status', 'Pasangan klien ditandai untuk ditinjau (kasus K5).');

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K5', $case->kind);
        $this->assertSame('client', $case->entry_type);
        $this->assertSame((int) $primary->id, (int) $case->entry_id);

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K5', $opened['kind']);

        $resolved = app(ConflictCaseService::class)->resolve((int) $case->id, 'A', $admin);
        $this->assertSame('A', $resolved->chosen_option);

        $this->assertSame((int) $primary->id, (int) DB::table('clients')->where('id', $duplicate->id)->value('merged_into_id'));
        $this->assertSame((int) $primary->id, (int) $schedule->fresh()->client_id);

        $this->assertSame($documentCountBefore, DB::table('documents')->count());
        $this->assertSame(
            (int) $primary->id,
            (int) DB::table('documents')->where('id', $draftInvoice->id)->value('client_id'),
        );
        $finalRow = DB::table('documents')->where('id', $finalInvoice->id)->first();
        $this->assertNotNull($finalRow);
        $this->assertSame('Dibayar sebagian', $finalRow->status);
        $this->assertSame($finalInvoice->number, $finalRow->number);
        $this->assertSame((int) $finalInvoice->total, (int) $finalRow->total);

        $this->assertSame($paymentCountBefore, DB::table('payments')->count());
        $payment = DB::table('payments')->where('id', $paymentId)->first();
        $this->assertNotNull($payment);
        $this->assertSame(200_000, (int) $payment->amount);
        $this->assertSame((int) $finalInvoice->id, (int) $payment->invoice_id);

        $mergedAudit = DB::table('audit_logs')
            ->where('action', 'clients_merged')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($mergedAudit);
        $mergedChanges = json_decode((string) $mergedAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains((int) $draftInvoice->id, $mergedChanges['moved']['documents']);
        $this->assertContains((int) $finalInvoice->id, $mergedChanges['held']['documents']);

        $closed = $this->auditRow('conflict_resolved');
        $this->assertSame('K5', $closed['kind']);
        $this->assertSame('A', $closed['chosen_option']);
    }

    public function test_k6_pengeluaran_mirip_membuka_kasus_default_dan_tercatat_di_audit(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $firstRaw = '[27/12, 09:00] Teknisi: beli ram 250rb buat Bu Contoh';
        [$expense] = $this->createExpenseViaMessage($firstRaw, $this->buContohExpenseEntry(), 151);

        $secondRaw = '[27/12, 09:05] Teknisi: beli kipas angin 250rb buat Bu Contoh';
        $this->processEntry($secondRaw, $this->buContohExpenseEntry('Kipas angin'), 152);

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K6', $case->kind);
        $this->assertSame('expense', $case->entry_type);
        $this->assertNull($case->resolved_at);

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K6', $opened['kind']);
        $this->assertSame((int) $expense->id, (int) $opened['entry_id']);

        $admin = $this->admin();
        $resolved = app(ConflictCaseService::class)->resolve((int) $case->id, 'A', $admin);
        $this->assertSame('A', $resolved->chosen_option);
        $this->assertNotNull($resolved->resolved_at);

        $closed = $this->auditRow('conflict_resolved');
        $this->assertSame('K6', $closed['kind']);
        $this->assertSame('A', $closed['chosen_option']);
    }

    public function test_k7_tempelan_duplikat_opsi_default_otomatis_selesai_dan_tercatat_di_audit(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $raw = '[27/12, 09:00] Teknisi: beli ram 250rb buat Bu Contoh';
        [$expense] = $this->createExpenseViaMessage($raw, $this->buContohExpenseEntry(), 161);

        $this->bindAi([$raw => $this->buContohExpenseEntry()]);
        $duplicate = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
            'message_id' => 162,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($duplicate);
        $duplicate = $duplicate->fresh();

        $this->assertSame(1, Expense::query()->count());

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K7', $case->kind);
        $this->assertSame('A', $case->chosen_option);
        $this->assertNotNull($case->resolved_at);

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K7', $opened['kind']);

        $resolved = DB::table('audit_logs')
            ->where('action', 'conflict_resolved')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($resolved);
        $this->assertSame('system', $resolved->actor);
        $changes = json_decode((string) $resolved->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('K7', $changes['kind']);
        $this->assertSame('A', $changes['chosen_option']);

        $reply = $this->outboundPayload("entry:{$duplicate->update_id}:reply");
        $this->assertStringContainsString('Sudah tercatat sebagai', (string) ($reply['text'] ?? ''));
        $this->assertStringContainsString((string) $expense->code, (string) ($reply['text'] ?? ''));
    }

    public function test_k4_belum_teruji(): void
    {
        $this->markTestIncomplete('K4 (tabrakan jadwal) belum diuji khusus di sini; deteksi K4 tercakup pengujian lain.');
    }

    public function test_k8_kelebihan_bayar_lewat_web_menolak_default_lalu_menyelesaikan_kasus(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindRenderer();
        $this->flushRouteControllers();

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $invoice->refresh();

        $rejected = $this->postPayment($admin, $invoice, ['amount' => '99999999']);
        $rejected->assertSessionHasErrors('overpayment');
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('conflict_cases')->count());

        Settings::set('conflict.K8', 'C', 'admin');

        $saved = $this->postPayment($admin, $invoice, ['amount' => '99999999']);
        $saved->assertRedirect();
        $saved->assertSessionHas('status', 'Pembayaran melebihi sisa tagihan disimpan untuk ditinjau.');

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K8', $case->kind);
        $this->assertSame('payment', $case->entry_type);
        $this->assertNull($case->entry_id);
        $this->assertNull($case->resolved_at);

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K8', $opened['kind']);

        $resolved = $this->actingAs($admin)->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", [
            'option' => 'A',
        ]);
        $resolved->assertRedirect();
        $resolved->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $caseRow = DB::table('conflict_cases')->where('id', $case->id)->first();
        $this->assertSame('A', $caseRow->chosen_option);
        $this->assertNotNull($caseRow->resolved_at);

        $payment = DB::table('payments')->orderByDesc('id')->first();
        $this->assertNotNull($payment);
        $this->assertSame(99_999_999, (int) $payment->amount);
        $this->assertSame((int) $caseRow->entry_id, (int) $payment->id);

        $closed = $this->auditRow('conflict_resolved');
        $this->assertSame('K8', $closed['kind']);
        $this->assertSame('A', $closed['chosen_option']);
    }

    public function test_k9_pembayaran_mirip_lewat_web_menolak_default_lalu_menyelesaikan_kasus(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindRenderer();
        $this->flushRouteControllers();

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $invoice->refresh();

        $first = $this->postPayment($admin, $invoice, ['amount' => '50000', 'method' => 'transfer']);
        $first->assertRedirect();
        $this->assertSame(1, DB::table('payments')->count());
        $firstId = (int) DB::table('payments')->orderByDesc('id')->value('id');

        $rejected = $this->postPayment($admin, $invoice, ['amount' => '50000', 'method' => 'transfer']);
        $rejected->assertSessionHasErrors('similar');
        $this->assertSame(1, DB::table('payments')->count());

        Settings::set('conflict.K9', 'B', 'admin');

        $second = $this->postPayment($admin, $invoice, ['amount' => '50000', 'method' => 'transfer']);
        $second->assertRedirect();
        $this->assertSame(2, DB::table('payments')->count());
        $secondId = (int) DB::table('payments')->orderByDesc('id')->value('id');
        $this->assertNotSame($firstId, $secondId);

        $case = DB::table('conflict_cases')->orderByDesc('id')->first();
        $this->assertNotNull($case);
        $this->assertSame('K9', $case->kind);
        $this->assertSame('payment', $case->entry_type);
        $this->assertNull($case->resolved_at);

        $opened = $this->auditRow('conflict_opened');
        $this->assertSame('K9', $opened['kind']);

        $resolved = $this->actingAs($admin)->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", [
            'option' => 'B',
        ]);
        $resolved->assertRedirect();
        $resolved->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $caseRow = DB::table('conflict_cases')->where('id', $case->id)->first();
        $this->assertSame('B', $caseRow->chosen_option);
        $this->assertNotNull($caseRow->resolved_at);
        $this->assertSame(1, DB::table('payments')->where('reversal_of_id', $secondId)->count());
        $this->assertSame(0, DB::table('payments')->where('reversal_of_id', $firstId)->count());

        $closed = $this->auditRow('conflict_resolved');
        $this->assertSame('K9', $closed['kind']);
        $this->assertSame('B', $closed['chosen_option']);
    }

    public function test_k11_buka_kunci_dan_ganti_dokumen_lewat_web_tercatat_di_audit(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindRenderer();
        $this->flushRouteControllers();

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');

        $locked = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($locked, $admin);
        $locked->refresh();

        $unlock = $this->actingAs($admin)->post("/dokumen/{$locked->id}/buka-kunci", [
            'reason' => 'Alasan buka kunci pengujian',
        ]);
        $unlock->assertRedirect("/dokumen/{$locked->id}");
        $unlock->assertSessionHas('status', 'Kunci dokumen dibuka.');
        $this->assertNotNull(DB::table('documents')->where('id', $locked->id)->value('unlocked_at'));

        $replaced = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($replaced, $admin);
        $replaced->refresh();

        $before = (int) DB::table('documents')->max('id');
        $replace = $this->actingAs($admin)->post("/dokumen/{$replaced->id}/ganti-baru", [
            'reason' => 'Alasan ganti dokumen pengujian',
        ]);
        $replace->assertRedirect();
        $replace->assertSessionHas('status', 'Dokumen baru dibuat sebagai Draft. Dokumen lama ditandai Dibatalkan.');

        $old = DB::table('documents')->where('id', $replaced->id)->first();
        $this->assertSame('Dibatalkan', $old->status);

        $newId = (int) DB::table('documents')->max('id');
        $this->assertGreaterThan($before, $newId);
        $this->assertSame('Draft', DB::table('documents')->where('id', $newId)->value('status'));

        $this->assertGreaterThanOrEqual(
            1,
            DB::table('audit_logs')->where('action', 'like', '%unlock%')->orWhere('action', 'like', '%replace%')->count()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buContohExpenseEntry(string $item = 'RAM uji'): array
    {
        return $this->expenseEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            'kategori' => 'sparepart',
            'nama_barang' => $item,
            'status_bayar' => 'sudah',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buContohScheduleEntry(string $time, string $problem): array
    {
        return $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => $time, 'bubble_index' => 0],
            'masalah' => $problem,
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function processEntry(string $raw, array $entry, int $messageId): IncomingMessage
    {
        $this->bindAi([$raw => $entry]);
        $message = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
            'message_id' => $messageId,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($message);

        return $message->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditRow(string $action): array
    {
        $row = DB::table('audit_logs')
            ->where('action', $action)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($row, "Audit {$action} tidak ditemukan.");

        $changes = json_decode((string) $row->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($changes);

        return $changes;
    }
}
