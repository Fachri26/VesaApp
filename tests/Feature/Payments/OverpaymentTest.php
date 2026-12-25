<?php

namespace Tests\Feature\Payments;

use App\Enums\ConflictKind;
use App\Exceptions\Payments\OverpaymentException;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Payments\PaymentService;
use App\Services\Settings\Settings;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OverpaymentTest extends TestCase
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

    public function test_kelebihan_bayar_opsi_a_default_menolak_lalu_as_overpayment_menyimpan_kredit(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        try {
            app(PaymentService::class)->record(
                (int) $invoice->id,
                '2026-12-18',
                500_000,
                'transfer',
                null,
                $admin,
            );
            $this->fail('Kelebihan bayar tanpa penanda seharusnya ditolak OverpaymentException.');
        } catch (OverpaymentException $exception) {
            $this->assertSame(375_000, $exception->sisa);
            $this->assertSame(125_000, $exception->kelebihan);
        }

        $rejected = $this->postPayment($admin, $invoice, ['amount' => '500000']);
        $rejected->assertSessionHasErrors('overpayment');
        $this->assertStringContainsString('125.000', (string) session('errors')->first('overpayment'));
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame('Dibayar sebagian', $invoice->fresh()?->status?->value);

        $accepted = $this->postPayment($admin, $invoice, ['amount' => '500000', 'as_overpayment' => true]);
        $accepted->assertRedirect("/dokumen/{$invoice->id}");
        $accepted->assertSessionHas('status', 'Pembayaran berhasil dicatat.');

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status?->value);
        $this->assertSame(4, $invoice->version);

        $rows = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $overpayment = $rows->last();
        $this->assertSame(500_000, (int) $overpayment->amount);
        $this->assertTrue((bool) $overpayment->is_overpayment);
        $this->assertSame('kelebihan bayar', (string) $overpayment->notes);
        $this->assertSame(125_000, app(PaymentService::class)->creditBalance((int) $invoice->id));

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(700_000, $props['payment_summary']['net']);
                $this->assertSame(0, $props['payment_summary']['remaining']);
                $this->assertSame(125_000, $props['payment_summary']['overpaid']);
                $this->assertSame('0', $props['payment_summary']['sisa']);
                $this->assertSame('125000', $props['payment_summary']['kredit']);
                $this->assertSame('Kelebihan bayar', $props['payments'][1]['label']);
                $this->assertTrue($props['payments'][1]['is_overpayment']);
            });
    }

    public function test_kelebihan_bayar_opsi_b_diterima_langsung_tanpa_dialog(): void
    {
        Settings::set('conflict.K8', 'B', 'admin@contoh.test');

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        $accepted = $this->postPayment($admin, $invoice, ['amount' => '500000']);
        $accepted->assertSessionHasNoErrors();
        $accepted->assertSessionHas('status', 'Pembayaran berhasil dicatat.');

        $rows = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertTrue((bool) $rows->last()->is_overpayment);
        $this->assertSame('kelebihan bayar', (string) $rows->last()->notes);
        $this->assertSame('Lunas', $invoice->fresh()?->status?->value);
        $this->assertSame(125_000, app(PaymentService::class)->creditBalance((int) $invoice->id));
    }

    public function test_kelebihan_bayar_opsi_c_membuka_kasus_k8_tanpa_pembayaran_lalu_resolve_terima_atau_tolak(): void
    {
        $conflicts = app(ConflictCaseService::class);
        $this->assertSame('A', $conflicts->defaultOption(ConflictKind::K8));
        $this->assertSame(
            ['A' => 'Terima sebagai kelebihan bayar', 'B' => 'Tolak pembayaran'],
            $conflicts->options(ConflictKind::K8),
        );

        Settings::set('conflict.K8', 'C', 'admin@contoh.test');

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        $pending = $this->postPayment($admin, $invoice, ['amount' => '500000']);
        $pending->assertRedirect("/dokumen/{$invoice->id}");
        $pending->assertSessionHas('status', 'Pembayaran melebihi sisa tagihan disimpan untuk ditinjau.');

        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());

        $case = DB::table('conflict_cases')->where('kind', 'K8')->first();
        $this->assertNotNull($case);
        $this->assertSame('payment', (string) $case->entry_type);
        $this->assertNull($case->entry_id);
        $this->assertNull($case->parse_result_id);
        $this->assertNull($case->resolved_at);

        $proposed = json_decode((string) $case->proposed, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $invoice->id, $proposed['invoice_id']);
        $this->assertSame('2026-12-18', $proposed['paid_on']);
        $this->assertSame(500_000, $proposed['amount']);
        $this->assertSame('transfer', $proposed['method']);
        $this->assertNull($proposed['notes']);

        $openedAudit = DB::table('audit_logs')
            ->where('action', 'conflict_opened')
            ->where('entry_type', 'payment')
            ->first();
        $this->assertNotNull($openedAudit);
        $this->assertNull($openedAudit->entry_id);

        $resolve = $this->actingAs($admin)->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", [
            'option' => 'A',
            'note' => 'Terima sebagai kredit klien',
        ]);
        $resolve->assertRedirect();
        $resolve->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $resolvedCase = DB::table('conflict_cases')->where('id', $case->id)->first();
        $this->assertSame('A', (string) $resolvedCase->chosen_option);
        $this->assertSame($admin->id, (int) $resolvedCase->resolved_by);
        $this->assertNotNull($resolvedCase->resolved_at);

        $rows = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $payment = $rows->last();
        $this->assertSame(500_000, (int) $payment->amount);
        $this->assertTrue((bool) $payment->is_overpayment);
        $this->assertSame('kelebihan bayar', (string) $payment->notes);
        $this->assertSame((int) $payment->id, (int) $resolvedCase->entry_id);
        $this->assertSame('Lunas', $invoice->fresh()?->status?->value);
        $this->assertSame(125_000, app(PaymentService::class)->creditBalance((int) $invoice->id));

        $resolvedAudit = DB::table('audit_logs')
            ->where('action', 'conflict_resolved')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($resolvedAudit);
        $this->assertSame((int) $payment->id, (int) $resolvedAudit->entry_id);
        $resolvedChanges = json_decode((string) $resolvedAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $payment->id, $resolvedChanges['entry_id']);

        $secondInvoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($secondInvoice, $admin);
        $this->postPayment($admin, $secondInvoice, ['amount' => '200000'])->assertSessionHas('status');
        $this->postPayment($admin, $secondInvoice, ['amount' => '500000'])
            ->assertSessionHas('status', 'Pembayaran melebihi sisa tagihan disimpan untuk ditinjau.');

        $secondCase = DB::table('conflict_cases')->where('kind', 'K8')->where('id', '!=', $case->id)->first();
        $this->assertNotNull($secondCase);
        $this->assertNull($secondCase->entry_id);

        $reject = $this->actingAs($admin)->post("/perlu-ditinjau/bentrok/{$secondCase->id}/selesaikan", [
            'option' => 'B',
        ]);
        $reject->assertRedirect();
        $reject->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $secondResolved = DB::table('conflict_cases')->where('id', $secondCase->id)->first();
        $this->assertSame('B', (string) $secondResolved->chosen_option);
        $this->assertNull($secondResolved->entry_id);
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $secondInvoice->id)->count());
        $this->assertSame('Dibayar sebagian', $secondInvoice->fresh()?->status?->value);
        $this->assertSame(0, app(PaymentService::class)->creditBalance((int) $secondInvoice->id));

        $rejectAudit = DB::table('audit_logs')
            ->where('action', 'conflict_resolved')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($rejectAudit);
        $this->assertNull($rejectAudit->entry_id);
    }
}
