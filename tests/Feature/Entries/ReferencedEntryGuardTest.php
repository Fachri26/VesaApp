<?php

namespace Tests\Feature\Entries;

use App\Enums\EntryType;
use App\Exceptions\Entries\ReferencedEntryException;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Bot\CommandRouter;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Entries\ReferencedEntryGuard;
use App\Services\Expenses\ExpenseService;
use App\Services\Schedules\ScheduleCancellationService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReferencedEntryGuardTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Storage::fake('private');
        $this->app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
        {
            public function render(array $payload): string
            {
                return "%PDF-1.4\n% ".hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))."\n";
            }
        });
    }

    public function test_jadwal_dirujuk_invoice_terkirim_menolak_hapus_permanen_dan_bisa_dibatalkan_dengan_alasan(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $schedule = $this->insertSchedule($client, 'J-12');
        $guard = app(ReferencedEntryGuard::class);

        $invoice = $this->createInvoiceDraft($admin, $client, $contact, ['schedule_id' => $schedule->id]);

        $this->assertFalse($guard->isReferenced(EntryType::Schedule, (int) $schedule->id));
        $this->assertSame([], $guard->referencingDocuments(EntryType::Schedule, (int) $schedule->id));
        $guard->assertDeletable(EntryType::Schedule, (int) $schedule->id);

        $this->finalize($invoice, $admin);

        $this->assertTrue($guard->isReferenced(EntryType::Schedule, (int) $schedule->id));
        $this->assertSame(['001/VC/XII/2026'], $guard->documentNumbers(EntryType::Schedule, (int) $schedule->id));
        $documents = $guard->referencingDocuments(EntryType::Schedule, (int) $schedule->id);
        $this->assertCount(1, $documents);
        $this->assertSame((int) $invoice->id, $documents[0]['id']);
        $this->assertSame('001/VC/XII/2026', $documents[0]['number']);
        $this->assertSame('Terkirim', $documents[0]['status']);
        $this->assertFalse($documents[0]['unlocked']);

        try {
            $guard->assertDeletable(EntryType::Schedule, (int) $schedule->id);
            $this->fail('Hapus permanen jadwal yang dirujuk seharusnya ditolak.');
        } catch (ReferencedEntryException $exception) {
            $this->assertStringContainsString('001/VC/XII/2026', $exception->getMessage());
            $this->assertStringContainsString('Batalkan dengan alasan', $exception->getMessage());
        }

        $cancellation = app(ScheduleCancellationService::class);

        try {
            $cancellation->cancel($schedule, 1, '   ', $admin);
            $this->fail('Pembatalan tanpa alasan seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->assertSame('terjadwal', $schedule->fresh()?->status?->value);

        $reason = 'Klien membatalkan kunjungan setelah invoice terbit';
        $cancelled = $cancellation->cancel($schedule, 1, $reason, $admin);

        $this->assertTrue($cancelled->trashed());
        $this->assertNotNull($cancelled->deleted_at);
        $this->assertSame('dibatalkan', $cancelled->status?->value);
        $this->assertSame(2, $cancelled->version);

        $stored = Schedule::query()->withTrashed()->findOrFail($schedule->id);
        $this->assertSame('dibatalkan', $stored->status?->value);
        $this->assertNotNull($stored->deleted_at);
        $this->assertSame(2, $stored->version);

        $invoice->refresh();
        $this->assertSame((int) $schedule->id, (int) $invoice->schedule_id);
        $this->assertSame('001/VC/XII/2026', $invoice->number);

        $updatedAudit = DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'schedule.updated')
            ->first();
        $this->assertNotNull($updatedAudit);
        $this->assertSame('admin@contoh.test', $updatedAudit->actor);

        $cancelAudit = DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'entry_cancelled_referenced')
            ->first();
        $this->assertNotNull($cancelAudit);
        $this->assertSame('admin@contoh.test', $cancelAudit->actor);
        $changes = json_decode((string) $cancelAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($reason, $changes['reason']);
        $this->assertSame(['001/VC/XII/2026'], $changes['documents']);
        $this->assertSame('J-12', $changes['before']['code']);
        $this->assertSame('terjadwal', $changes['before']['status']);
        $this->assertSame((int) $client->id, $changes['before']['client_id']);

        $this->assertTrue($guard->isReferenced(EntryType::Schedule, (int) $schedule->id));

        try {
            $cancellation->cancel($schedule, 2, 'Pembatalan kedua atas jadwal yang sama', $admin);
            $this->fail('Pembatalan kedua seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
        }

        $this->assertSame(2, $stored->fresh()?->version);
    }

    public function test_bot_batal_jadwal_dirujuk_dijawab_arahan_web_dengan_nomor_invoice(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $schedule = $this->insertSchedule($client, 'J-12');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact, ['schedule_id' => $schedule->id]);
        $this->finalize($invoice, $admin);

        $message = $this->incoming(['raw_text' => 'batal J-12']);

        $this->assertTrue(app(CommandRouter::class)->handle($message));

        $outbound = DB::table('outbound_messages')
            ->where('idempotency_key', "cmd:{$message->update_id}:reply")
            ->first();
        $this->assertNotNull($outbound);
        $text = (string) (json_decode((string) $outbound->payload, true, 512, JSON_THROW_ON_ERROR)['text'] ?? '');
        $this->assertStringContainsString('J-12', $text);
        $this->assertStringContainsString('001/VC/XII/2026', $text);
        $this->assertStringContainsString('admin di web dengan alasan', $text);

        $stored = Schedule::query()->withTrashed()->findOrFail($schedule->id);
        $this->assertSame('terjadwal', $stored->status?->value);
        $this->assertNull($stored->deleted_at);
        $this->assertSame(1, $stored->version);
        $this->assertSame(0, DB::table('audit_logs')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('action', 'entry_cancelled_referenced')
            ->count());
    }

    public function test_pengeluaran_dirujuk_item_invoice_terkirim_menolak_perubahan_nominal_dan_tautan(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $otherClient = Client::factory()->create(['name' => 'Toko Lain']);
        $schedule = $this->insertSchedule($client, 'J-12');
        $otherSchedule = $this->insertSchedule($client, 'J-13');
        $category = ExpenseCategory::factory()->create(['name' => 'transport']);

        $invoice = $this->createInvoiceDraft($admin, $client, $contact, ['schedule_id' => $schedule->id]);
        $items = DB::table('document_items')
            ->where('document_id', $invoice->id)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $this->assertCount(3, $items);

        $this->finalize($invoice, $admin);

        $expense = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
            'document_item_id' => $items[0],
            'amount' => 200_000,
            'spent_on' => '2026-12-22',
            'paid_on' => '2026-12-22',
            'status' => 'sudah_dibayar',
            'supplier' => 'Toko Sinar Jaya',
            'notes' => 'Pembelian awal',
        ]);

        $guard = app(ReferencedEntryGuard::class);
        $this->assertTrue($guard->isReferenced(EntryType::Expense, (int) $expense->id));
        $this->assertSame(['001/VC/XII/2026'], $guard->documentNumbers(EntryType::Expense, (int) $expense->id));

        try {
            $guard->assertDeletable(EntryType::Expense, (int) $expense->id);
            $this->fail('Hapus permanen pengeluaran yang dirujuk seharusnya ditolak.');
        } catch (ReferencedEntryException $exception) {
            $this->assertStringContainsString('001/VC/XII/2026', $exception->getMessage());
        }

        $this->actingAs($admin)
            ->from("/pengeluaran/{$expense->id}/ubah")
            ->put("/pengeluaran/{$expense->id}", $this->expenseUpdatePayload($expense, ['amount' => 250_000]))
            ->assertRedirect("/pengeluaran/{$expense->id}/ubah")
            ->assertSessionHasErrors('amount');

        $this->actingAs($admin)
            ->from("/pengeluaran/{$expense->id}/ubah")
            ->put("/pengeluaran/{$expense->id}", $this->expenseUpdatePayload($expense, [
                'client_id' => $otherClient->id,
                'schedule_id' => null,
            ]))
            ->assertRedirect("/pengeluaran/{$expense->id}/ubah")
            ->assertSessionHasErrors('client_id');

        $this->actingAs($admin)
            ->from("/pengeluaran/{$expense->id}/ubah")
            ->put("/pengeluaran/{$expense->id}", $this->expenseUpdatePayload($expense, [
                'schedule_id' => $otherSchedule->id,
            ]))
            ->assertRedirect("/pengeluaran/{$expense->id}/ubah")
            ->assertSessionHasErrors('schedule_id');

        $expense->refresh();
        $this->assertSame(200_000, $expense->amount);
        $this->assertSame((int) $client->id, $expense->client_id);
        $this->assertSame((int) $schedule->id, $expense->schedule_id);
        $this->assertSame($items[0], $expense->document_item_id);
        $this->assertSame(1, $expense->version);

        try {
            app(ExpenseService::class)->updateExpense(
                $expense,
                $this->expenseUpdatePayload($expense, ['document_item_id' => $items[1]]),
                $admin,
            );
            $this->fail('Perubahan tautan item dokumen terkunci seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document_item_id', $exception->errors());
        }

        $this->actingAs($admin)
            ->put("/pengeluaran/{$expense->id}", $this->expenseUpdatePayload($expense, [
                'notes' => 'Catatan baru boleh diubah',
            ]))
            ->assertRedirect("/pengeluaran/{$expense->id}/ubah");

        $expense->refresh();
        $this->assertSame(2, $expense->version);
        $this->assertSame('Catatan baru boleh diubah', $expense->notes);
        $this->assertSame(200_000, $expense->amount);
        $this->assertSame($items[0], $expense->document_item_id);

        $this->actingAs($admin)
            ->from('/pengeluaran')
            ->delete("/pengeluaran/{$expense->id}")
            ->assertSessionHasErrors('reason');

        $this->assertNull($expense->fresh()?->deleted_at);

        $reason = 'Pengeluaran salah catat setelah dokumen final';
        $this->actingAs($admin)
            ->delete("/pengeluaran/{$expense->id}", ['reason' => $reason])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', 'Pengeluaran dibatalkan dan tautan dokumen dipertahankan.');

        $trashed = Expense::query()->withTrashed()->findOrFail($expense->id);
        $this->assertNotNull($trashed->deleted_at);
        $this->assertSame($items[0], $trashed->document_item_id);
        $this->assertSame((int) $schedule->id, $trashed->schedule_id);
        $this->assertSame((int) $client->id, $trashed->client_id);
        $this->assertSame(200_000, $trashed->amount);

        $cancelledAudit = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->where('action', 'expense.cancelled')
            ->first();
        $this->assertNotNull($cancelledAudit);
        $cancelledChanges = json_decode((string) $cancelledAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($reason, $cancelledChanges['reason']);

        $referencedAudit = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->where('action', 'entry_cancelled_referenced')
            ->first();
        $this->assertNotNull($referencedAudit);
        $referencedChanges = json_decode((string) $referencedAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($reason, $referencedChanges['reason']);
        $this->assertSame(['001/VC/XII/2026'], $referencedChanges['documents']);
        $this->assertSame(200_000, $referencedChanges['before']['amount']);
        $this->assertSame($items[0], $referencedChanges['before']['document_item_id']);
    }

    public function test_pengeluaran_dirujuk_dokumen_draft_tidak_terkunci_dan_target_item_terkunci_ditolak(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $category = ExpenseCategory::factory()->create(['name' => 'sparepart']);
        $service = app(ExpenseService::class);

        $draft = $this->createInvoiceDraft($admin, $client, $contact);
        $draftItems = DB::table('document_items')
            ->where('document_id', $draft->id)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $draftExpense = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'document_item_id' => $draftItems[0],
            'amount' => 100_000,
            'item_name' => 'RAM 8GB',
            'status' => 'sudah_dibayar',
        ]);

        $this->actingAs($admin)
            ->put("/pengeluaran/{$draftExpense->id}", $this->expenseUpdatePayload($draftExpense, [
                'amount' => 125_000,
                'item_name' => 'RAM 8GB',
            ]))
            ->assertRedirect("/pengeluaran/{$draftExpense->id}/ubah");

        $draftExpense->refresh();
        $this->assertSame(125_000, $draftExpense->amount);
        $this->assertSame(2, $draftExpense->version);

        $this->actingAs($admin)
            ->delete("/pengeluaran/{$draftExpense->id}")
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', 'Pengeluaran dihapus.');

        $trashedDraftExpense = Expense::query()->withTrashed()->findOrFail($draftExpense->id);
        $this->assertNotNull($trashedDraftExpense->deleted_at);
        $this->assertSame(0, DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $draftExpense->id)
            ->where('action', 'entry_cancelled_referenced')
            ->count());

        $this->finalize($draft, $admin);

        $freeExpense = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'document_item_id' => null,
            'amount' => 150_000,
            'item_name' => 'Thermal paste',
            'status' => 'sudah_dibayar',
        ]);

        $data = $this->expenseUpdatePayload($freeExpense, [
            'item_name' => 'Thermal paste',
            'document_item_id' => $draftItems[1],
        ]);

        try {
            $service->updateExpense($freeExpense, $data, $admin);
            $this->fail('Menautkan pengeluaran ke item dokumen final terkunci seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document_item_id', $exception->errors());
        }

        $this->assertNull($freeExpense->fresh()?->document_item_id);
        $this->assertSame(150_000, $freeExpense->fresh()?->amount);

        $this->actingAs($admin)
            ->put("/pengeluaran/{$freeExpense->id}", $this->expenseUpdatePayload($freeExpense, [
                'amount' => 175_000,
                'item_name' => 'Thermal paste',
            ]))
            ->assertRedirect("/pengeluaran/{$freeExpense->id}/ubah");

        $freeExpense->refresh();
        $this->assertSame(175_000, $freeExpense->amount);
        $this->assertSame(2, $freeExpense->version);

        $this->actingAs($admin)
            ->delete("/pengeluaran/{$freeExpense->id}")
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', 'Pengeluaran dihapus.');

        $this->assertNotNull($freeExpense->fresh()?->deleted_at);
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $freeExpense->id)
            ->where('action', 'expense.deleted')
            ->count());
        $this->assertSame(0, DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $freeExpense->id)
            ->where('action', 'expense.cancelled')
            ->count());
    }

    public function test_pengeluaran_dirujuk_dokumen_terbuka_kuncinya_boleh_ganti_tautan_ke_item_dokumen_terbuka(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $category = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $items = DB::table('document_items')
            ->where('document_id', $invoice->id)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $this->finalize($invoice, $admin);

        $expense = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'document_item_id' => $items[0],
            'amount' => 100_000,
            'item_name' => 'RAM 8GB',
            'status' => 'sudah_dibayar',
        ]);

        $service = app(ExpenseService::class);

        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Koreksi tautan item pengeluaran'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $expense->refresh();
        $updated = $service->updateExpense(
            $expense,
            $this->expenseUpdatePayload($expense, ['document_item_id' => $items[1]]),
            $admin,
        );

        $this->assertSame($items[1], $updated->document_item_id);
        $this->assertSame(100_000, $updated->amount);

        $this->actingAs($admin)
            ->from("/pengeluaran/{$updated->id}/ubah")
            ->put("/pengeluaran/{$updated->id}", $this->expenseUpdatePayload($updated, [
                'amount' => 120_000,
                'item_name' => 'RAM 8GB',
            ]))
            ->assertRedirect("/pengeluaran/{$updated->id}/ubah")
            ->assertSessionHasErrors('amount');

        $updated->refresh();
        $this->assertSame(100_000, $updated->amount);
        $this->assertSame(2, $updated->version);
        $this->assertSame($items[1], $updated->document_item_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createInvoiceDraft(User $admin, Client $client, Contact $contact, array $overrides = []): Document
    {
        $this->actingAs($admin)
            ->post('/dokumen', array_merge([
                'type' => 'invoice',
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'schedule_id' => null,
                'subject' => 'Servis komputer dan jaringan',
                'job_location' => 'Jl. Melati 1',
                'issued_on' => '2026-12-10',
                'due_on' => '2026-12-17',
                'work_completed_on' => '2026-12-09',
                'valid_until' => null,
                'estimated_days' => null,
                'payment_terms' => null,
                'warranty' => null,
                'notes' => 'Bayar paling lambat 7 hari.',
                'discount' => '25000',
                'items' => [
                    ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '225000'],
                    ['type' => 'sparepart', 'description' => 'RAM 8GB', 'qty' => '1', 'unit' => 'pcs', 'unit_price' => '350000'],
                    ['type' => 'jasa', 'description' => 'Konsultasi', 'qty' => '1', 'unit' => 'paket', 'unit_price' => '25000'],
                ],
            ], $overrides))
            ->assertRedirect();

        return Document::query()->latest('id')->firstOrFail();
    }

    private function finalize(Document $document, User $actor): void
    {
        app(DocumentFinalizer::class)->finalize((int) $document->id, $actor->email);
    }

    /**
     * @return array{0: Client, 1: Contact}
     */
    private function clientWithContact(string $name): array
    {
        $client = Client::factory()->create(['name' => $name]);
        $contact = Contact::factory()->create(['name' => 'Budi']);
        $client->contacts()->attach($contact);

        return [$client, $contact];
    }

    private function insertSchedule(Client $client, string $code): Schedule
    {
        $id = DB::table('schedules')->insertGetId([
            'code' => $code,
            'client_id' => $client->id,
            'contact_id' => null,
            'job_type' => 'laptop_komputer',
            'starts_at' => '2026-12-12 02:00:00+00:00',
            'window_end' => null,
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Jl. Melati No. 7',
            'problem' => 'Servis laptop',
            'status' => 'terjadwal',
            'completed_on' => null,
            'version' => 1,
            'deleted_at' => null,
            'reminder_enabled' => true,
        ]);

        return Schedule::query()->withTrashed()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function expenseUpdatePayload(Expense $expense, array $overrides = []): array
    {
        return array_merge([
            'version' => (int) $expense->version,
            'amount' => (int) $expense->amount,
            'category_id' => (int) $expense->category_id,
            'spent_on' => $expense->spent_on?->toDateString() ?? '2026-12-22',
            'item_name' => $expense->item_name,
            'supplier' => $expense->supplier,
            'notes' => $expense->notes,
            'status' => $expense->status?->value ?? 'sudah_dibayar',
            'paid_on' => $expense->paid_on?->toDateString() ?? '2026-12-22',
            'client_id' => $expense->client_id,
            'schedule_id' => $expense->schedule_id,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (990000 + $sequence);
        $sequence++;

        $id = DB::table('pesan_masuk')->insertGetId(array_merge([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 10,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => 'batal J-12',
            'content_hash' => null,
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC')->format('Y-m-d H:i:sP'),
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ], $overrides));

        return IncomingMessage::query()->findOrFail($id);
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }
}
