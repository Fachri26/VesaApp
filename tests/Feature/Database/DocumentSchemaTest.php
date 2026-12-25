<?php

namespace Tests\Feature\Database;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ItemType;
use App\Enums\PaymentMethod;
use App\Models\BusinessProfile;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentCounter;
use App\Models\DocumentItem;
use App\Models\DocumentSnapshot;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\ReceiptPayment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_nomor_dokumen_terkait_status_dan_unik(): void
    {
        $client = Client::factory()->create();

        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['status' => 'Draft', 'number' => 'INV-1']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['status' => 'Terkirim', 'number' => null]));

        $this->insertDocument($client->id, ['status' => 'Terkirim', 'number' => 'INV-1']);
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['status' => 'Terkirim', 'number' => 'INV-1']));

        // Draft tanpa nomor boleh lebih dari satu.
        $this->insertDocument($client->id);
        $this->insertDocument($client->id);
        $this->assertSame(3, Document::query()->count());
    }

    public function test_uang_dokumen_dan_pembayaran_menolak_desimal_dan_nilai_tidak_sah(): void
    {
        $client = Client::factory()->create();
        $document = Document::factory()->create(['client_id' => $client->id]);

        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['total' => '100.5']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['discount' => '100.5']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['total' => '-1']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['discount' => '-1']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['tax_percent' => '-1']));

        $this->assertQueryFails(fn () => $this->insertPayment(['amount' => '100.5']));
        $this->assertQueryFails(fn () => $this->insertPayment(['amount' => '0']));
        $this->assertQueryFails(fn () => $this->insertPayment(['amount' => '-5']));
        $this->insertPayment(['amount' => '250000']);

        $this->assertSame(250000, Payment::query()->firstOrFail()->amount);

        $this->assertQueryFails(fn () => $this->insertDocumentItem($document->id, ['unit_price' => '100.5']));
        $this->assertQueryFails(fn () => $this->insertDocumentItem($document->id, ['unit_price' => '-1']));
        $this->assertQueryFails(fn () => $this->insertDocumentItem($document->id, ['qty' => '0']));
        $this->assertQueryFails(fn () => $this->insertDocumentItem($document->id, ['qty' => '-1']));

        $item = DocumentItem::factory()->create(['document_id' => $document->id, 'unit_price' => 150000]);
        $this->assertSame(150000, $item->fresh()->unit_price);
    }

    public function test_status_hanya_sesuai_jenis_dokumen(): void
    {
        $client = Client::factory()->create();

        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['type' => 'receipt', 'status' => 'Lunas', 'number' => 'KW-1']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['type' => 'quote', 'status' => 'Lunas', 'number' => 'SP-1']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['type' => 'invoice', 'status' => 'Terbit', 'number' => 'INV-2']));
        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['type' => 'lainnya', 'status' => 'Draft']));

        $this->insertDocument($client->id, ['type' => 'receipt', 'status' => 'Terbit', 'number' => 'KW-1']);
        $this->insertDocument($client->id, ['type' => 'quote', 'status' => 'Disetujui', 'number' => 'SP-1']);
        $this->insertDocument($client->id, ['type' => 'invoice', 'status' => 'Dibayar sebagian', 'number' => 'INV-2']);

        $this->assertSame(
            ['Draft', 'Terkirim', 'Menunggu Cair', 'Dibayar sebagian', 'Lunas', 'Dibatalkan'],
            DocumentStatus::forType(DocumentType::Invoice),
        );
    }

    public function test_invoice_wajib_jatuh_tempo_dan_source_quote_hanya_dari_quote(): void
    {
        $client = Client::factory()->create();
        $quote = Document::factory()->quote()->create(['client_id' => $client->id]);
        $otherInvoice = Document::factory()->create(['client_id' => $client->id]);

        $this->assertQueryFails(fn () => $this->insertDocument($client->id, ['due_on' => null]));

        $this->assertQueryFails(fn () => $this->insertDocument($client->id, [
            'source_quote_id' => $otherInvoice->id,
        ]));

        $invoice = Document::factory()->create([
            'client_id' => $client->id,
            'source_quote_id' => $quote->id,
        ]);
        $this->assertSame($quote->id, $invoice->sourceQuote->id);

        $this->assertQueryFails(fn () => DB::statement(
            'UPDATE documents SET source_quote_id = id WHERE id = ?',
            [$invoice->id],
        ));

        $this->assertQueryFails(fn () => $this->insertDocument($client->id, [
            'type' => 'quote',
            'due_on' => null,
            'source_quote_id' => $quote->id,
        ]));
    }

    public function test_payments_dan_receipt_payments_menegakkan_relasi_dan_pembalikan_unik(): void
    {
        $client = Client::factory()->create();
        $invoice = Document::factory()->terkirim()->create(['client_id' => $client->id, 'total' => 575000]);
        $receipt = Document::factory()->receipt()->create(['client_id' => $client->id]);

        $this->assertQueryFails(fn () => $this->insertPayment(['invoice_id' => null, 'category' => null]));
        $this->assertQueryFails(fn () => $this->insertPayment(['invoice_id' => $invoice->id, 'category' => 'penjualan_langsung']));
        $this->assertQueryFails(fn () => $this->insertPayment(['invoice_id' => null, 'category' => 'lainnya']));
        $this->assertQueryFails(fn () => $this->insertPayment(['invoice_id' => null, 'category' => 'servis_langsung', 'method' => '']));

        $payment = Payment::factory()->forInvoice($invoice)->create(['amount' => 200000]);
        $this->assertSame($invoice->id, $payment->invoice->id);
        $this->assertNull($payment->category);

        $direct = Payment::factory()->create(['category' => 'servis_langsung']);
        $this->assertNull($direct->invoice_id);

        DB::statement("SELECT public.fn_document_add_grant(NULL, 'pembayaran', 'uji', 'fixture', NULL)");

        $this->insertPayment([
            'invoice_id' => null,
            'category' => 'penjualan_langsung',
            'reversal_of_id' => $payment->id,
        ]);

        $this->assertQueryFails(fn () => $this->insertPayment([
            'invoice_id' => null,
            'category' => 'penjualan_langsung',
            'reversal_of_id' => $payment->id,
        ]));

        DB::table('receipt_payments')->insert(['receipt_id' => $receipt->id, 'payment_id' => $payment->id]);
        $this->assertQueryFails(fn () => DB::table('receipt_payments')->insert([
            'receipt_id' => $receipt->id,
            'payment_id' => $payment->id,
        ]));

        $this->assertSame(1, ReceiptPayment::query()->count());
        $this->assertSame($receipt->id, ReceiptPayment::query()->firstOrFail()->receipt->id);
    }

    public function test_business_profile_hanya_satu_baris_dan_counter_tervalidasi(): void
    {
        $profile = BusinessProfile::factory()->create();
        $this->assertSame(1, $profile->id);

        $this->assertQueryFails(fn () => BusinessProfile::factory()->create());
        $this->assertQueryFails(fn () => BusinessProfile::factory()->create(['id' => 2]));

        $counter = DocumentCounter::factory()->create(['type' => 'invoice', 'year' => 2026, 'last_number' => 0]);
        $this->assertSame(0, $counter->last_number);

        $this->assertQueryFails(fn () => DocumentCounter::factory()->create(['type' => 'invoice', 'year' => 2026]));
        $this->assertQueryFails(fn () => DB::table('document_counters')->insert([
            'type' => 'lainnya',
            'year' => 2026,
            'last_number' => 0,
        ]));
        $this->assertQueryFails(fn () => DocumentCounter::factory()->create(['type' => 'quote', 'year' => 2026, 'last_number' => -1]));
    }

    public function test_snapshot_unik_per_versi_dan_item_menjaga_fk_pengeluaran(): void
    {
        $document = Document::factory()->create();
        DB::statement("SELECT public.fn_document_add_grant(?, 'finalisasi', 'uji', 'fixture', NULL)", [$document->id]);
        $snapshot = DocumentSnapshot::factory()->create(['document_id' => $document->id, 'version' => 1]);

        $this->assertSame(['contoh' => 'data'], $snapshot->fresh()->data);
        $this->assertQueryFails(fn () => DocumentSnapshot::factory()->create([
            'document_id' => $document->id,
            'version' => 1,
        ]));
        $this->assertQueryFails(fn () => DocumentSnapshot::factory()->create([
            'document_id' => $document->id,
            'version' => 0,
        ]));

        $item = DocumentItem::factory()->create(['document_id' => $document->id]);
        $expense = Expense::factory()->create(['document_item_id' => $item->id]);

        $this->assertSame($item->id, $expense->fresh()->document_item_id);
        $this->assertSame(1, $item->expenses()->count());

        $item->delete();
        $this->assertNull($expense->fresh()->document_item_id);
    }

    public function test_enum_dan_relasi_model_dokumen(): void
    {
        $this->assertSame(['invoice', 'quote', 'receipt'], DocumentType::values());
        $this->assertSame(['jasa', 'sparepart', 'paket', 'material'], ItemType::values());
        $this->assertSame(['tunai', 'transfer', 'lainnya'], PaymentMethod::values());

        $document = Document::factory()->create(['total' => 375000]);
        $item = DocumentItem::factory()->create(['document_id' => $document->id, 'type' => ItemType::Sparepart->value]);
        $payment = Payment::factory()->forInvoice($document)->create();

        $this->assertSame(375000, $document->fresh()->total);
        $this->assertIsInt($document->fresh()->total);
        $this->assertSame('document', $document->entryType());
        $this->assertSame(1, $document->versionNumber());
        $this->assertSame(1, $document->items()->count());
        $this->assertSame(1, $document->payments()->count());
        $this->assertSame($document->id, $item->document->id);
        $this->assertSame($document->id, $payment->invoice->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertDocument(int $clientId, array $overrides = []): int
    {
        $data = array_merge([
            'type' => 'invoice',
            'number' => null,
            'client_id' => $clientId,
            'issued_on' => '2026-12-25',
            'due_on' => '2027-01-01',
            'discount' => 0,
            'tax_percent' => 0,
            'total' => 0,
            'status' => 'Draft',
            'version' => 1,
        ], $overrides);

        $columns = array_keys($data);
        $placeholders = array_map(
            fn (string $column): string => in_array($column, ['discount', 'tax_percent', 'total', 'version'], true)
                ? (string) $data[$column]
                : '?',
            $columns,
        );
        $bindings = [];

        foreach ($columns as $column) {
            if (! in_array($column, ['discount', 'tax_percent', 'total', 'version'], true)) {
                $bindings[] = $data[$column];
            }
        }

        return (int) DB::table('documents')->insertGetId(array_combine(
            $columns,
            array_map(fn (string $column, string $placeholder): mixed => $placeholder === '?' ? $data[$column] : DB::raw($placeholder), $columns, $placeholders),
        ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertPayment(array $overrides = []): int
    {
        $data = array_merge([
            'invoice_id' => null,
            'reversal_of_id' => null,
            'paid_on' => '2026-12-25',
            'amount' => '100000',
            'method' => 'tunai',
            'category' => 'penjualan_langsung',
            'is_overpayment' => false,
        ], $overrides);

        return (int) DB::table('payments')->insertGetId([
            'invoice_id' => $data['invoice_id'],
            'reversal_of_id' => $data['reversal_of_id'],
            'paid_on' => $data['paid_on'],
            'amount' => DB::raw((string) $data['amount']),
            'method' => $data['method'],
            'category' => $data['category'],
            'is_overpayment' => $data['is_overpayment'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertDocumentItem(int $documentId, array $overrides = []): int
    {
        $data = array_merge([
            'document_id' => $documentId,
            'type' => 'jasa',
            'description' => 'Jasa uji',
            'qty' => '1',
            'unit' => 'unit',
            'unit_price' => '100000',
            'position' => 0,
        ], $overrides);

        return (int) DB::table('document_items')->insertGetId([
            'document_id' => $data['document_id'],
            'type' => $data['type'],
            'description' => $data['description'],
            'qty' => DB::raw((string) $data['qty']),
            'unit' => $data['unit'],
            'unit_price' => DB::raw((string) $data['unit_price']),
            'position' => $data['position'],
        ]);
    }

    private function assertQueryFails(callable $callback): void
    {
        try {
            // Savepoint agar transaksi RefreshDatabase tetap sehat setelah query ditolak.
            DB::transaction(static function () use ($callback): void {
                $callback();
            });
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Query seharusnya ditolak oleh constraint PostgreSQL.');
    }
}
