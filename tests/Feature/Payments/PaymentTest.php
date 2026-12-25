<?php

namespace Tests\Feature\Payments;

use App\Services\Payments\PaymentService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class PaymentTest extends TestCase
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

    public function test_dp_pelunasan_status_version_audit_dan_sisa_dikirim_string(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->assertSame('Terkirim', $invoice->status?->value);
        $this->assertSame(2, $invoice->version);

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertTrue($props['document']['can_record_payment']);
                $this->assertTrue($props['document']['can_mark_waiting']);
                $this->assertTrue($props['document']['can_cancel']);
                $this->assertSame('575000', $props['payment_summary']['sisa']);
                $this->assertSame('0', $props['payment_summary']['kredit']);
            });

        $dp = $this->postPayment($admin, $invoice);
        $dp->assertRedirect("/dokumen/{$invoice->id}");
        $dp->assertSessionHas('status', 'Pembayaran berhasil dicatat.');

        $invoice->refresh();
        $this->assertSame('Dibayar sebagian', $invoice->status?->value);
        $this->assertSame(3, $invoice->version);

        $payments = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $this->assertCount(1, $payments);
        $first = $payments->first();
        $this->assertSame('2026-12-18', (string) $first->paid_on);
        $this->assertSame(200_000, (int) $first->amount);
        $this->assertSame('transfer', (string) $first->method);
        $this->assertNull($first->notes);
        $this->assertFalse((bool) $first->is_overpayment);

        $audit = DB::table('audit_logs')
            ->where('action', 'payment_recorded')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(200_000, $changes['amount']);
        $this->assertSame('Terkirim', $changes['status']['from']);
        $this->assertSame('Dibayar sebagian', $changes['status']['to']);

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(200_000, $props['payment_summary']['net']);
                $this->assertSame(375_000, $props['payment_summary']['remaining']);
                $this->assertSame('375000', $props['payment_summary']['sisa']);
                $this->assertSame('0', $props['payment_summary']['kredit']);
                $this->assertSame('DP', $props['payments'][0]['label']);
            });

        $settlement = $this->postPayment($admin, $invoice, ['amount' => '375000']);
        $settlement->assertRedirect("/dokumen/{$invoice->id}");
        $settlement->assertSessionHas('status', 'Pembayaran berhasil dicatat.');

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status?->value);
        $this->assertSame(4, $invoice->version);
        $this->assertSame(0, app(PaymentService::class)->creditBalance((int) $invoice->id));
        $this->assertSame(575_000, (int) DB::table('payments')->where('invoice_id', $invoice->id)->whereNull('reversal_of_id')->sum('amount'));

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(575_000, $props['payment_summary']['net']);
                $this->assertSame(0, $props['payment_summary']['remaining']);
                $this->assertSame('0', $props['payment_summary']['sisa']);
                $this->assertFalse($props['document']['can_record_payment']);
                $this->assertFalse($props['document']['can_cancel']);
                $this->assertSame('DP', $props['payments'][0]['label']);
                $this->assertSame('Pelunasan', $props['payments'][1]['label']);
            });

        $rejected = $this->postPayment($admin, $invoice, ['amount' => '10000', 'paid_on' => '2026-12-19']);
        $rejected->assertSessionHasErrors('payment');
        $this->assertSame(2, DB::table('payments')->where('invoice_id', $invoice->id)->count());
    }

    public function test_tandai_menunggu_cair_dan_batalkan_invoice_hanya_bila_net_nol(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $waiting = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/menunggu-cair");
        $waiting->assertRedirect("/dokumen/{$invoice->id}");
        $waiting->assertSessionHas('status', 'Invoice ditandai menunggu cair.');

        $invoice->refresh();
        $this->assertSame('Menunggu Cair', $invoice->status?->value);
        $this->assertSame(3, $invoice->version);

        $statusAudit = DB::table('audit_logs')
            ->where('action', 'status_changed')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->first();
        $this->assertNotNull($statusAudit);
        $statusChanges = json_decode((string) $statusAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Terkirim', $statusChanges['from']);
        $this->assertSame('Menunggu Cair', $statusChanges['to']);

        $cancel = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/batalkan", [
            'reason' => 'Klien membatalkan pekerjaan',
        ]);
        $cancel->assertRedirect("/dokumen/{$invoice->id}");
        $cancel->assertSessionHas('status', 'Invoice dibatalkan.');

        $invoice->refresh();
        $this->assertSame('Dibatalkan', $invoice->status?->value);
        $this->assertSame(4, $invoice->version);

        $cancelAudit = DB::table('audit_logs')
            ->where('action', 'status_changed')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($cancelAudit);
        $cancelChanges = json_decode((string) $cancelAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Menunggu Cair', $cancelChanges['from']);
        $this->assertSame('Dibatalkan', $cancelChanges['to']);
        $this->assertSame('Klien membatalkan pekerjaan', $cancelChanges['reason']);

        $paymentOnCancelled = $this->postPayment($admin, $invoice);
        $paymentOnCancelled->assertSessionHasErrors('payment');
        $this->assertSame(0, DB::table('payments')->where('invoice_id', $invoice->id)->count());

        $paid = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($paid, $admin);
        $this->postPayment($admin, $paid, ['amount' => '200000'])->assertSessionHas('status');

        $blocked = $this->actingAs($admin)->post("/dokumen/{$paid->id}/batalkan", [
            'reason' => 'Klien membatalkan pekerjaan',
        ]);
        $blocked->assertSessionHasErrors('document');
        $this->assertSame('Dibayar sebagian', $paid->fresh()?->status?->value);

        $waitingBlocked = $this->actingAs($admin)->post("/dokumen/{$paid->id}/menunggu-cair");
        $waitingBlocked->assertSessionHasErrors('document');
        $this->assertSame('Dibayar sebagian', $paid->fresh()?->status?->value);
    }

    public function test_dp_pada_invoice_draft_tetap_draft_lalu_finalisasi_menjadi_dibayar_sebagian(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        $invoice->refresh();
        $this->assertSame('Draft', $invoice->status?->value);
        $this->assertSame(1, $invoice->version);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'payment_recorded')->where('entry_id', $invoice->id)->count());

        $this->finalizeInvoice($invoice, $admin);

        $this->assertSame('Dibayar sebagian', $invoice->status?->value);
        $this->assertSame(2, $invoice->version);
        $this->assertSame('001/VC/XII/2026', $invoice->number);
    }

    public function test_pengguna_non_admin_403_method_put_delete_405_dan_sql_langsung_ditolak(): void
    {
        $admin = $this->admin();
        $developer = $this->developer();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');

        $this->actingAs($developer)
            ->post("/dokumen/{$invoice->id}/pembayaran", $this->paymentPayload(['amount' => '10000']))
            ->assertForbidden();
        $this->actingAs($developer)
            ->post("/pembayaran/{$paymentId}/balik", ['reason' => 'Salah nominal pembayaran'])
            ->assertForbidden();

        $this->actingAs($admin)->put("/dokumen/{$invoice->id}/pembayaran", $this->paymentPayload())->assertStatus(405);
        $this->actingAs($admin)->delete("/dokumen/{$invoice->id}/pembayaran")->assertStatus(405);
        $this->actingAs($admin)->put("/pembayaran/{$paymentId}/balik", ['reason' => 'Salah nominal pembayaran'])->assertStatus(405);
        $this->actingAs($admin)->delete("/pembayaran/{$paymentId}/balik")->assertStatus(405);

        foreach (['update' => ['amount' => 1], 'delete' => []] as $operation => $changes) {
            try {
                DB::transaction(function () use ($paymentId, $operation, $changes): void {
                    if ($operation === 'update') {
                        DB::table('payments')->where('id', $paymentId)->update($changes);
                    } else {
                        DB::table('payments')->where('id', $paymentId)->delete();
                    }
                });
                $this->fail("Operasi {$operation} langsung pada payments seharusnya ditolak trigger.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('PAYMENT_REJECTED', $exception->getMessage());
            }
        }

        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());
    }

    public function test_validasi_tanggal_masa_depan_nominal_dan_penanda_kelebihan_bayar(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $future = $this->postPayment($admin, $invoice, ['paid_on' => '2999-01-01']);
        $future->assertSessionHasErrors('paid_on');

        $decimal = $this->postPayment($admin, $invoice, ['amount' => '200000.5']);
        $decimal->assertSessionHasErrors('amount');

        $zero = $this->postPayment($admin, $invoice, ['amount' => '0']);
        $zero->assertSessionHasErrors('amount');

        $blankMethod = $this->postPayment($admin, $invoice, ['method' => '   ']);
        $blankMethod->assertSessionHasErrors('method');

        $wrongOverpaymentFlag = $this->postPayment($admin, $invoice, ['amount' => '200000', 'as_overpayment' => true]);
        $wrongOverpaymentFlag->assertSessionHasErrors('payment');

        $this->assertSame(0, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame('Terkirim', $invoice->fresh()?->status?->value);
    }

    public function test_record_direct_sale_menyimpan_pembayaran_tanpa_invoice_dan_audit_sendiri(): void
    {
        $admin = $this->admin();
        $service = app(PaymentService::class);

        $payment = $service->recordDirectSale(
            '2026-12-18',
            300_000,
            'tunai',
            'servis_langsung',
            'Servis laptop',
            $admin,
        );

        $this->assertNull($payment->invoice_id);
        $this->assertNull($payment->reversal_of_id);
        $this->assertFalse($payment->is_overpayment);
        $this->assertSame('servis_langsung', $payment->category);
        $this->assertSame(300_000, $payment->amount);
        $this->assertSame('2026-12-18', $payment->paid_on?->toDateString());

        $audit = DB::table('audit_logs')
            ->where('action', 'payment_recorded')
            ->where('entry_type', 'payment')
            ->where('entry_id', $payment->id)
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('servis_langsung', $changes['category']);
        $this->assertSame(300_000, $changes['amount']);

        $this->expectException(InvalidArgumentException::class);
        $service->recordDirectSale('2026-12-18', 10_000, 'tunai', 'lain', null, $admin);
    }
}
