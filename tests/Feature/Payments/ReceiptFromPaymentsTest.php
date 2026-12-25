<?php

namespace Tests\Feature\Payments;

use App\Models\Document;
use App\Services\Payments\ReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptFromPaymentsTest extends TestCase
{
    use InteractsWithPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->bindRenderer();
    }

    public function test_kwitansi_dari_dua_pembayaran_invoice_tidak_menambah_pembayaran_dan_nomor_kw(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->assertSame('Terkirim', $invoice->status?->value);

        $this->postPayment($admin, $invoice, ['paid_on' => '2026-12-18', 'amount' => '200000'])
            ->assertRedirect("/dokumen/{$invoice->id}");
        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-20',
            'amount' => '375000',
            'method' => 'tunai',
            'confirm_similar' => false,
        ])->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status?->value);
        $this->assertSame(2, DB::table('payments')->where('invoice_id', $invoice->id)->count());

        $payments = DB::table('payments')
            ->where('invoice_id', $invoice->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $receiptable = app(ReceiptService::class)->receiptablePayments((int) $invoice->id);
        $this->assertCount(2, $receiptable);
        $this->assertSame(['DP', 'Pelunasan'], array_column($receiptable, 'label'));

        $response = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'payment_ids' => $payments,
            'issued_on' => '2026-12-25',
        ]);

        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();
        $response->assertRedirect("/dokumen/kwitansi/{$receipt->id}/ubah");
        $response->assertSessionHas('status', 'Draft kwitansi berhasil dibuat dari pembayaran.');

        $this->assertSame('Draft', $receipt->status?->value);
        $this->assertNull($receipt->number);
        $this->assertSame('receipt', $receipt->type?->value);
        $this->assertSame((int) $client->id, (int) $receipt->client_id);
        $this->assertSame((int) $contact->id, (int) $receipt->contact_id);
        $this->assertSame(575_000, (int) $receipt->total);
        $this->assertSame('2026-12-25', $receipt->issued_on?->toDateString());
        $this->assertSame('Pelunasan pembayaran invoice '.$invoice->number, $receipt->subject);
        $this->assertNull($receipt->due_on);
        $this->assertSame(0, DB::table('document_items')->where('document_id', $receipt->id)->count());
        $this->assertSame(2, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->count());
        $this->assertSame(2, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, DB::table('payments')->whereNull('invoice_id')->count());

        $edit = $this->actingAs($admin)->get("/dokumen/kwitansi/{$receipt->id}/ubah");
        $edit->assertOk()->assertInertia(function ($page) use ($client): void {
            $props = $page->toArray()['props'];
            $this->assertSame('Documents/ReceiptForm', $page->toArray()['component']);
            $this->assertSame('from_invoice', $props['document']['source']);
            $this->assertSame('Campuran', $props['document']['receipt_details']['method']);
            $this->assertSame((int) $client->id, $props['document']['client_id']);
            $this->assertTrue($props['document']['can_finalize']);
            $this->assertSame(['DP', 'Pelunasan'], array_column($props['document']['linked_payments'], 'label'));
            $this->assertSame(575_000, $props['document']['total']);
        });

        $genericEdit = $this->actingAs($admin)->get("/dokumen/{$receipt->id}/ubah");
        $genericEdit->assertOk()->assertInertia(function ($page): void {
            $this->assertSame('Documents/ReceiptForm', $page->toArray()['component']);
        });

        $detail = DB::table('receipt_details')->where('document_id', $receipt->id)->first();
        $this->assertNotNull($detail);
        $this->assertNull($detail->payer_name);
        $this->assertNull($detail->category);
        $this->assertSame('Campuran', $detail->method);

        $finalize = $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan");
        $finalize->assertRedirect("/dokumen/{$receipt->id}");
        $finalize->assertSessionHas('status', 'Kwitansi berhasil difinalkan.');

        $receipt->refresh();
        $this->assertSame('Terbit', $receipt->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);
        $this->assertSame(2, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->count());
        $this->assertSame(2, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, DB::table('payments')->whereNull('invoice_id')->count());
        $this->assertSame(575_000, (int) DB::table('payments')->where('invoice_id', $invoice->id)->sum('amount'));
        $this->assertSame('Lunas', $invoice->fresh()?->status?->value);
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $receipt->id)->count());

        $snapshot = json_decode((string) DB::table('document_snapshots')
            ->where('document_id', $receipt->id)
            ->orderByDesc('version')
            ->value('data'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Campuran', $snapshot['receipt']['method']);
        $this->assertSame(575_000, $snapshot['receipt']['amount']);
        $this->assertCount(2, $snapshot['receipt']['payment_ids']);
        $this->assertSame('Bea meterai mengikuti ketentuan yang berlaku.', $snapshot['receipt']['stamp_note']);

        $second = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'payment_ids' => $payments,
            'issued_on' => '2026-12-25',
        ]);
        $second->assertSessionHasErrors('payment_ids');
        $this->assertSame(1, Document::query()->where('type', 'receipt')->count());
        $this->assertSame(2, DB::table('receipt_payments')->count());
    }

    public function test_draft_dari_pembayaran_dapat_disunting_dihapus_dan_pembayaran_tersedia_kembali(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['paid_on' => '2026-12-18', 'amount' => '200000'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');

        $create = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'payment_ids' => [$paymentId],
            'issued_on' => '2026-12-25',
        ]);
        $create->assertRedirect();

        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();
        $this->assertSame('DP pembayaran invoice '.$invoice->number, $receipt->subject);
        $this->assertSame(200_000, (int) $receipt->total);

        $update = $this->actingAs($admin)->put("/dokumen/kwitansi/{$receipt->id}", [
            'version' => 1,
            'issued_on' => '2026-12-24',
            'subject' => 'Kwitansi DP servis',
            'notes' => 'Catatan DP',
        ]);
        $update->assertRedirect("/dokumen/kwitansi/{$receipt->id}/ubah");

        $receipt->refresh();
        $this->assertSame(2, (int) $receipt->version);
        $this->assertSame('Kwitansi DP servis', $receipt->subject);
        $this->assertSame('Catatan DP', $receipt->notes);
        $this->assertSame('2026-12-24', $receipt->issued_on?->toDateString());
        $this->assertSame(200_000, (int) $receipt->total);
        $this->assertSame(1, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->count());
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());

        $stale = $this->actingAs($admin)->put("/dokumen/kwitansi/{$receipt->id}", [
            'version' => 1,
            'issued_on' => '2026-12-24',
            'subject' => 'Perubahan basi',
        ]);
        $stale->assertStatus(409);
        $stale->assertSessionHasErrors('version');

        $delete = $this->actingAs($admin)->delete("/dokumen/kwitansi/{$receipt->id}");
        $delete->assertRedirect('/dokumen?tab=kwitansi');

        $this->assertNull(Document::query()->find($receipt->id));
        $this->assertSame(0, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->count());
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());

        $receiptable = app(ReceiptService::class)->receiptablePayments((int) $invoice->id);
        $this->assertCount(1, $receiptable);
        $this->assertSame($paymentId, $receiptable[0]['id']);
    }

    public function test_pembayaran_dibalik_atau_pembalik_tidak_dapat_dikwitansi(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['paid_on' => '2026-12-18', 'amount' => '200000'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');

        $this->actingAs($admin)->post("/pembayaran/{$paymentId}/balik", [
            'reason' => 'Pembayaran dikembalikan ke klien',
        ])->assertRedirect("/dokumen/{$invoice->id}");

        $receiptable = app(ReceiptService::class)->receiptablePayments((int) $invoice->id);
        $this->assertSame([], $receiptable);

        $response = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'payment_ids' => [$paymentId],
            'issued_on' => '2026-12-25',
        ]);
        $response->assertSessionHasErrors('payment_ids');
        $this->assertSame(0, Document::query()->where('type', 'receipt')->count());
    }

    public function test_pembayaran_kelebihan_bayar_dikwitansi_penuh_dan_detail_kw_menampilkan_peringatan_bila_dibalik(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['paid_on' => '2026-12-18', 'amount' => '700000'])
            ->assertSessionHasErrors('overpayment');

        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-18',
            'amount' => '700000',
            'as_overpayment' => true,
        ])->assertRedirect("/dokumen/{$invoice->id}");

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');
        $this->assertTrue((bool) DB::table('payments')->where('id', $paymentId)->value('is_overpayment'));

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'payment_ids' => [$paymentId],
            'issued_on' => '2026-12-25',
        ])->assertRedirect();

        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();
        $this->assertSame(700_000, (int) $receipt->total);

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");

        $receipt->refresh();
        $this->assertSame('Terbit', $receipt->status?->value);

        $this->actingAs($admin)->post("/pembayaran/{$paymentId}/balik", [
            'reason' => 'Kelebihan bayar dikembalikan ke klien',
        ])->assertRedirect("/dokumen/{$invoice->id}");

        $show = $this->actingAs($admin)->get("/dokumen/{$receipt->id}");
        $show->assertOk()->assertInertia(function ($page) use ($receipt): void {
            $props = $page->toArray()['props'];
            $this->assertSame('Terbit', $props['document']['status']);
            $this->assertTrue($props['document']['has_reversed_payment']);
            $this->assertStringContainsString(
                'telah dibalik',
                (string) $props['document']['payment_warning'],
            );
            $this->assertCount(1, $props['receipt_payments']);
            $this->assertTrue($props['receipt_payments'][0]['reversed']);
            $this->assertFalse($props['document']['can_replace']);
            $this->assertTrue($props['document']['can_cancel']);
            $this->assertSame($receipt->number, $props['document']['number']);
        });
    }
}
