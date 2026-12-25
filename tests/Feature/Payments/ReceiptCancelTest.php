<?php

namespace Tests\Feature\Payments;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptCancelTest extends TestCase
{
    use InteractsWithPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->bindRenderer();
    }

    /**
     * @return array{0: Document, 1: array<int, int>, 2: User}
     */
    private function finalizedReceiptFromPayments(): array
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['paid_on' => '2026-12-18', 'amount' => '200000'])
            ->assertRedirect("/dokumen/{$invoice->id}");
        $this->postPayment($admin, $invoice, ['paid_on' => '2026-12-20', 'amount' => '375000'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $payments = DB::table('payments')
            ->where('invoice_id', $invoice->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'payment_ids' => $payments,
            'issued_on' => '2026-12-25',
        ])->assertRedirect();

        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");

        return [$receipt->fresh(), $payments, $admin];
    }

    public function test_membatalkan_kwitansi_terbit_dengan_alasan_tidak_mengubah_pembayaran_dan_nomor_tidak_dipakai_ulang(): void
    {
        [$receipt, $payments, $admin] = $this->finalizedReceiptFromPayments();
        $this->assertSame('Terbit', $receipt->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);
        $this->assertSame(2, DB::table('payments')->count());

        $response = $this->actingAs($admin)->post("/dokumen/{$receipt->id}/batalkan", [
            'reason' => 'Kwitansi salah nama penerima',
        ]);

        $response->assertRedirect("/dokumen/{$receipt->id}");
        $response->assertSessionHas('status', 'Kwitansi dibatalkan.');

        $receipt->refresh();
        $this->assertSame('Dibatalkan', $receipt->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);
        $this->assertSame(2, DB::table('payments')->count());
        $this->assertSame(0, DB::table('payments')->whereNotNull('reversal_of_id')->count());
        $this->assertSame(575_000, (int) DB::table('payments')->sum('amount'));
        $this->assertSame(2, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->count());

        $audit = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $receipt->id)
            ->where('action', 'status_changed')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Terbit', $changes['from']);
        $this->assertSame('Dibatalkan', $changes['to']);
        $this->assertSame('Kwitansi salah nama penerima', $changes['reason']);

        // Setelah dibatalkan, pembayaran yang sama dapat dikwitansi lagi.
        $invoiceId = (int) DB::table('payments')->whereIn('id', $payments)->value('invoice_id');
        $again = $this->actingAs($admin)->post("/dokumen/{$invoiceId}/kwitansi-dari-pembayaran", [
            'payment_ids' => $payments,
            'issued_on' => '2026-12-25',
        ]);
        $again->assertRedirect();

        $second = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();
        $this->assertNotSame((int) $receipt->id, (int) $second->id);
        $this->assertSame('Draft', $second->status?->value);

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$second->id}/finalkan")
            ->assertRedirect("/dokumen/{$second->id}");

        $second->refresh();
        $this->assertSame('Terbit', $second->status?->value);
        $this->assertSame('KW-002/VC/XII/2026', $second->number);
        $this->assertSame(2, DB::table('payments')->count());
    }

    public function test_pembatalan_kwitansi_tanpa_alasan_ditolak(): void
    {
        [$receipt, , $admin] = $this->finalizedReceiptFromPayments();

        $response = $this->actingAs($admin)->post("/dokumen/{$receipt->id}/batalkan", [
            'reason' => '',
        ]);
        $response->assertSessionHasErrors('reason');

        $this->assertSame('Terbit', $receipt->fresh()?->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->fresh()?->number);
    }

    public function test_membatalkan_kwitansi_langsung_tidak_membalik_pembayaran_dan_draft_tidak_dapat_dibatalkan(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/dokumen/kwitansi', [
            'issued_on' => '2026-12-25',
            'payer_name' => 'Budi Santoso',
            'category' => 'servis_langsung',
            'method' => 'tunai',
            'subject' => 'Perbaikan laptop',
            'notes' => '',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '300000'],
            ],
            'discount' => '0',
        ])->assertRedirect();

        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $draftCancel = $this->actingAs($admin)->post("/dokumen/{$receipt->id}/batalkan", [
            'reason' => 'Draft belum terbit',
        ]);
        $draftCancel->assertSessionHasErrors('document');
        $this->assertSame('Draft', $receipt->fresh()?->status?->value);

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");

        $receipt->refresh();
        $this->assertSame('Terbit', $receipt->status?->value);
        $this->assertSame(1, DB::table('payments')->count());
        $paymentId = (int) DB::table('payments')->value('id');

        $cancel = $this->actingAs($admin)->post("/dokumen/{$receipt->id}/batalkan", [
            'reason' => 'Kwitansi salah tanggal',
        ]);
        $cancel->assertRedirect("/dokumen/{$receipt->id}");
        $cancel->assertSessionHas('status', 'Kwitansi dibatalkan.');

        $this->assertSame('Dibatalkan', $receipt->fresh()?->status?->value);
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->where('payment_id', $paymentId)->count());
        $this->assertSame(0, DB::table('payments')->whereNotNull('reversal_of_id')->count());
        $this->assertSame(300_000, (int) DB::table('payments')->where('id', $paymentId)->value('amount'));
    }

    public function test_non_admin_ditolak_403_untuk_pembatalan_kwitansi(): void
    {
        [$receipt] = $this->finalizedReceiptFromPayments();

        $this->actingAs($this->developer())
            ->post("/dokumen/{$receipt->id}/batalkan", ['reason' => 'Coba batalkan kwitansi'])
            ->assertForbidden();

        $this->assertSame('Terbit', $receipt->fresh()?->status?->value);
    }
}
