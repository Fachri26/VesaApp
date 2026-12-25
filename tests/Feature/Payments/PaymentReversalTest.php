<?php

namespace Tests\Feature\Payments;

use App\Models\Document;
use App\Services\Payments\PaymentLedger;
use App\Services\Payments\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentReversalTest extends TestCase
{
    use DatabaseMigrations;
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        $this->bindRenderer();
    }

    public function test_reverse_pelunasan_kembali_dibayar_sebagian_dan_penolakan_kedua_kali(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');
        $this->postPayment($admin, $invoice, ['amount' => '375000'])->assertSessionHas('status');

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status?->value);
        $this->assertSame(4, $invoice->version);

        $rows = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $dpId = (int) $rows[0]->id;
        $settlementId = (int) $rows[1]->id;

        $reason = 'Salah nominal pelunasan';
        $reverse = $this->actingAs($admin)->post("/pembayaran/{$settlementId}/balik", ['reason' => $reason]);
        $reverse->assertRedirect("/dokumen/{$invoice->id}");
        $reverse->assertSessionHas('status', 'Pembayaran berhasil dibalik.');
        $reverse->assertSessionMissing('warning');

        $invoice->refresh();
        $this->assertSame('Dibayar sebagian', $invoice->status?->value);
        $this->assertSame(5, $invoice->version);
        $this->assertSame(200_000, app(PaymentLedger::class)->net((int) $invoice->id));
        $this->assertSame(375_000, app(PaymentLedger::class)->sisa((int) $invoice->id));

        $reversal = DB::table('payments')->where('reversal_of_id', $settlementId)->first();
        $this->assertNotNull($reversal);
        $this->assertSame($invoice->id, (int) $reversal->invoice_id);
        $this->assertSame(375_000, (int) $reversal->amount);
        $this->assertSame('transfer', (string) $reversal->method);
        $this->assertSame($reason, (string) $reversal->notes);
        $this->assertFalse((bool) $reversal->is_overpayment);
        $this->assertSame(
            CarbonImmutable::now('Asia/Jakarta')->toDateString(),
            CarbonImmutable::parse((string) $reversal->paid_on)->toDateString(),
        );

        $audit = DB::table('audit_logs')
            ->where('action', 'payment_reversed')
            ->where('entry_type', 'payment')
            ->where('entry_id', $settlementId)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', (string) $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $reversal->id, $changes['reversal_id']);
        $this->assertSame($reason, $changes['reason']);
        $this->assertSame(375_000, $changes['amount']);

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page) use ($reason): void {
                $props = $page->toArray()['props'];
                $this->assertSame(200_000, $props['payment_summary']['net']);
                $this->assertSame(375_000, $props['payment_summary']['remaining']);
                $this->assertSame('375000', $props['payment_summary']['sisa']);
                $this->assertCount(3, $props['payments']);
                $this->assertSame('DP', $props['payments'][0]['label']);
                $this->assertSame('Dibatalkan', $props['payments'][1]['label']);
                $this->assertTrue($props['payments'][1]['reversed']);
                $this->assertSame('Pembalik', $props['payments'][2]['label']);
                $this->assertTrue($props['payments'][2]['is_reversal']);
                $this->assertSame($reason, $props['payments'][2]['notes']);
            });

        $again = $this->actingAs($admin)->post("/pembayaran/{$settlementId}/balik", ['reason' => $reason]);
        $again->assertSessionHasErrors('payment');
        $this->assertStringContainsString('sudah dibalik', (string) session('errors')->first('payment'));

        $reverseReversal = $this->actingAs($admin)->post("/pembayaran/{$reversal->id}/balik", ['reason' => $reason]);
        $reverseReversal->assertSessionHasErrors('payment');
        $this->assertStringContainsString('tidak dapat dibalik', (string) session('errors')->first('payment'));

        $shortReason = $this->actingAs($admin)->post("/pembayaran/{$dpId}/balik", ['reason' => 'pendek']);
        $shortReason->assertSessionHasErrors('reason');

        $missingReason = $this->actingAs($admin)->post("/pembayaran/{$dpId}/balik", []);
        $missingReason->assertSessionHasErrors('reason');

        $this->assertSame(3, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame(200_000, app(PaymentLedger::class)->net((int) $invoice->id));
    }

    public function test_reverse_pembayaran_kelebihan_mengurangi_kredit_dan_kembali_dibayar_sebagian(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');
        $this->postPayment($admin, $invoice, ['amount' => '500000', 'as_overpayment' => true])->assertSessionHas('status');

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status?->value);
        $this->assertSame(125_000, app(PaymentService::class)->creditBalance((int) $invoice->id));

        $overpaymentId = (int) DB::table('payments')
            ->where('invoice_id', $invoice->id)
            ->where('is_overpayment', true)
            ->value('id');

        $reverse = $this->actingAs($admin)->post("/pembayaran/{$overpaymentId}/balik", [
            'reason' => 'Kelebihan bayar dikembalikan ke klien',
        ]);
        $reverse->assertRedirect("/dokumen/{$invoice->id}");
        $reverse->assertSessionHas('status', 'Pembayaran berhasil dibalik.');

        $invoice->refresh();
        $this->assertSame('Dibayar sebagian', $invoice->status?->value);
        $this->assertSame(200_000, app(PaymentLedger::class)->net((int) $invoice->id));
        $this->assertSame(0, app(PaymentService::class)->creditBalance((int) $invoice->id));

        $reversal = DB::table('payments')->where('reversal_of_id', $overpaymentId)->first();
        $this->assertNotNull($reversal);
        $this->assertSame(500_000, (int) $reversal->amount);
        $this->assertFalse((bool) $reversal->is_overpayment);
    }

    public function test_reverse_memberi_peringatan_bila_pembayaran_dirujuk_kwitansi_terbit(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');
        $receiptId = $this->createReceiptDraft($client->id, $contact->id, 200_000);
        DB::table('receipt_payments')->insert([
            'receipt_id' => $receiptId,
            'payment_id' => $paymentId,
        ]);

        $this->actingAs($admin)
            ->post("/dokumen/{$receiptId}/finalkan")
            ->assertRedirect("/dokumen/{$receiptId}");

        $receipt = Document::query()->findOrFail($receiptId);
        $this->assertSame('Terbit', $receipt->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);

        $reverse = $this->actingAs($admin)->post("/pembayaran/{$paymentId}/balik", [
            'reason' => 'Pembayaran dikembalikan ke klien',
        ]);
        $reverse->assertRedirect("/dokumen/{$invoice->id}");
        $reverse->assertSessionHas('status', 'Pembayaran berhasil dibalik.');
        $reverse->assertSessionHas(
            'warning',
            'Kwitansi KW-001/VC/XII/2026 tetap berlaku sebagai dokumen historis dan tidak berubah.',
        );

        $this->assertSame('Terbit', $receipt->fresh()?->status?->value);
        $this->assertSame(1, DB::table('receipt_payments')->where('receipt_id', $receiptId)->where('payment_id', $paymentId)->count());
        $this->assertSame(1, DB::table('payments')->where('reversal_of_id', $paymentId)->count());
        $this->assertSame('Terkirim', $invoice->fresh()?->status?->value);
    }

    public function test_reverse_penjualan_langsung_tanpa_invoice_berhasil(): void
    {
        $admin = $this->admin();
        $payment = app(PaymentService::class)->recordDirectSale(
            '2026-12-18',
            300_000,
            'tunai',
            'servis_langsung',
            'Servis laptop',
            $admin,
        );

        $reverse = $this->actingAs($admin)->post("/pembayaran/{$payment->id}/balik", [
            'reason' => 'Kwitansi langsung dibatalkan',
        ]);
        $reverse->assertRedirect();
        $reverse->assertSessionHas('status', 'Pembayaran berhasil dibalik.');
        $reverse->assertSessionMissing('warning');

        $reversal = DB::table('payments')->where('reversal_of_id', $payment->id)->first();
        $this->assertNotNull($reversal);
        $this->assertNull($reversal->invoice_id);
        $this->assertSame('servis_langsung', (string) $reversal->category);
        $this->assertSame(300_000, (int) $reversal->amount);
        $this->assertSame('Kwitansi langsung dibatalkan', (string) $reversal->notes);

        $again = $this->actingAs($admin)->post("/pembayaran/{$payment->id}/balik", [
            'reason' => 'Kwitansi langsung dibatalkan',
        ]);
        $again->assertSessionHasErrors('payment');
        $this->assertSame(1, DB::table('payments')->where('reversal_of_id', $payment->id)->count());
    }

    private function createReceiptDraft(int $clientId, int $contactId, int $amount): int
    {
        $receiptId = (int) DB::table('documents')->insertGetId([
            'type' => 'receipt',
            'number' => null,
            'client_id' => $clientId,
            'contact_id' => $contactId,
            'schedule_id' => null,
            'source_quote_id' => null,
            'subject' => 'Pelunasan pembayaran invoice',
            'job_location' => null,
            'issued_on' => '2026-12-18',
            'due_on' => null,
            'discount' => 0,
            'tax_percent' => 0,
            'total' => $amount,
            'status' => 'Draft',
            'version' => 1,
            'work_completed_on' => null,
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => null,
            'unlocked_at' => null,
            'unlocked_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('document_items')->insert([
            'document_id' => $receiptId,
            'type' => 'jasa',
            'description' => 'Pembayaran invoice',
            'qty' => 1,
            'unit' => 'paket',
            'unit_price' => $amount,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $receiptId;
    }
}
