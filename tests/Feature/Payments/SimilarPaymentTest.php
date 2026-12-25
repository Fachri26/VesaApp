<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\SimilarPaymentException;
use App\Services\Payments\PaymentLedger;
use App\Services\Payments\PaymentService;
use App\Services\Settings\Settings;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SimilarPaymentTest extends TestCase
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

    public function test_pembayaran_mirip_ditolak_lalu_confirm_similar_menyimpan_dan_mencatat_audit(): void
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
                200_000,
                'transfer',
                null,
                $admin,
            );
            $this->fail('Pembayaran mirip tanpa konfirmasi seharusnya ditolak SimilarPaymentException.');
        } catch (SimilarPaymentException $exception) {
            $this->assertCount(1, $exception->candidates);
            $this->assertStringContainsString('Rp 200.000', $exception->getMessage());
            $this->assertStringContainsString('transfer', $exception->getMessage());
        }

        $rejected = $this->postPayment($admin, $invoice, ['amount' => '200000']);
        $rejected->assertSessionHasErrors('similar');
        $this->assertStringContainsString('Rp 200.000', (string) session('errors')->first('similar'));
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());

        $confirmed = $this->postPayment($admin, $invoice, ['amount' => '200000', 'confirm_similar' => true]);
        $confirmed->assertRedirect("/dokumen/{$invoice->id}");
        $confirmed->assertSessionHas('status', 'Pembayaran berhasil dicatat.');

        $rows = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $second = $rows->last();
        $this->assertSame(200_000, (int) $second->amount);
        $this->assertSame('2026-12-18', (string) $second->paid_on);
        $this->assertSame('transfer', (string) $second->method);

        $audit = DB::table('audit_logs')
            ->where('action', 'payment_similar_confirmed')
            ->where('entry_type', 'payment')
            ->where('entry_id', $second->id)
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($changes['confirmed_similar']);
        $this->assertSame((int) $invoice->id, $changes['invoice_id']);
        $this->assertCount(1, $changes['candidates']);

        $invoice->refresh();
        $this->assertSame('Dibayar sebagian', $invoice->status?->value);
        $this->assertSame(400_000, app(PaymentLedger::class)->net((int) $invoice->id));
    }

    public function test_kandidat_di_luar_24_jam_atau_sudah_dibalik_tidak_menghalangi(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        DB::table('payments')->insert([
            'invoice_id' => $invoice->id,
            'reversal_of_id' => null,
            'paid_on' => '2026-12-18',
            'amount' => 200_000,
            'method' => 'transfer',
            'category' => null,
            'notes' => null,
            'is_overpayment' => false,
            'created_at' => now('UTC')->subHours(25),
            'updated_at' => now('UTC')->subHours(25),
        ]);

        $service = app(PaymentService::class);
        $fresh = $service->record((int) $invoice->id, '2026-12-18', 200_000, 'transfer', null, $admin);
        $this->assertSame(200_000, $fresh->amount);

        $secondInvoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($secondInvoice, $admin);
        $original = $service->record((int) $secondInvoice->id, '2026-12-18', 200_000, 'transfer', null, $admin);
        $service->reverse((int) $original->id, 'Salah catat pembayaran', $admin);
        $replacement = $service->record((int) $secondInvoice->id, '2026-12-18', 200_000, 'transfer', null, $admin);

        $this->assertSame(200_000, $replacement->amount);
        $this->assertSame(3, DB::table('payments')->where('invoice_id', $secondInvoice->id)->count());
        $this->assertSame(200_000, app(PaymentLedger::class)->net((int) $secondInvoice->id));
        $this->assertSame('Dibayar sebagian', $secondInvoice->fresh()?->status?->value);
    }

    public function test_opsi_k9_c_menolak_permanen_walau_dikonfirmasi(): void
    {
        Settings::set('conflict.K9', 'C', 'admin@contoh.test');

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        try {
            app(PaymentService::class)->record(
                (int) $invoice->id,
                '2026-12-18',
                200_000,
                'transfer',
                null,
                $admin,
                false,
                true,
            );
            $this->fail('Opsi K9=C seharusnya menolak permanen.');
        } catch (SimilarPaymentException $exception) {
            $this->assertStringContainsString('ditolak', $exception->getMessage());
        }

        $response = $this->postPayment($admin, $invoice, ['amount' => '200000', 'confirm_similar' => true]);
        $response->assertSessionHasErrors('similar');
        $this->assertStringContainsString('ditolak', (string) session('errors')->first('similar'));
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());
    }

    public function test_opsi_k9_b_menyimpan_lalu_membuka_kasus_dan_resolve_a_atau_b(): void
    {
        Settings::set('conflict.K9', 'B', 'admin@contoh.test');

        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertSessionHas('status');

        $second = $this->postPayment($admin, $invoice, ['amount' => '200000']);
        $second->assertSessionHasNoErrors();
        $second->assertSessionHas('status', 'Pembayaran berhasil dicatat.');

        $rows = DB::table('payments')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $secondPayment = $rows->last();

        $case = DB::table('conflict_cases')->where('kind', 'K9')->first();
        $this->assertNotNull($case);
        $this->assertSame('payment', (string) $case->entry_type);
        $this->assertSame((int) $secondPayment->id, (int) $case->entry_id);
        $proposed = json_decode((string) $case->proposed, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $secondPayment->id, $proposed['payment_id']);
        $this->assertCount(1, $proposed['candidates']);

        $resolveA = $this->actingAs($admin)->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", ['option' => 'A']);
        $resolveA->assertRedirect();
        $resolveA->assertSessionHas('status', 'Kasus bentrok diselesaikan.');
        $this->assertSame('A', (string) DB::table('conflict_cases')->where('id', $case->id)->value('chosen_option'));
        $this->assertSame(2, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, DB::table('payments')->where('reversal_of_id', $secondPayment->id)->count());

        $secondInvoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($secondInvoice, $admin);
        $this->postPayment($admin, $secondInvoice, ['amount' => '200000'])->assertSessionHas('status');
        $this->postPayment($admin, $secondInvoice, ['amount' => '200000'])->assertSessionHasNoErrors();

        $secondCase = DB::table('conflict_cases')->where('kind', 'K9')->where('id', '!=', $case->id)->first();
        $this->assertNotNull($secondCase);
        $secondCasePaymentId = (int) $secondCase->entry_id;

        $resolveB = $this->actingAs($admin)->post("/perlu-ditinjau/bentrok/{$secondCase->id}/selesaikan", ['option' => 'B']);
        $resolveB->assertRedirect();
        $resolveB->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $this->assertSame('B', (string) DB::table('conflict_cases')->where('id', $secondCase->id)->value('chosen_option'));
        $reversal = DB::table('payments')->where('reversal_of_id', $secondCasePaymentId)->first();
        $this->assertNotNull($reversal);
        $this->assertSame(200_000, (int) $reversal->amount);
        $this->assertSame('Pembayaran mirip dibalik setelah peninjauan', (string) $reversal->notes);
        $this->assertSame(200_000, app(PaymentLedger::class)->net((int) $secondInvoice->id));
        $this->assertSame('Dibayar sebagian', $secondInvoice->fresh()?->status?->value);
    }

    public function test_penjualan_langsung_mirip_ditolak_lalu_confirm_similar_dan_kategori_lain_juga_kandidat(): void
    {
        $admin = $this->admin();
        $service = app(PaymentService::class);

        $first = $service->recordDirectSale('2026-12-18', 300_000, 'tunai', 'servis_langsung', null, $admin);

        try {
            $service->recordDirectSale('2026-12-18', 300_000, 'tunai', 'penjualan_langsung', null, $admin);
            $this->fail('Penjualan langsung mirip seharusnya ditolak.');
        } catch (SimilarPaymentException $exception) {
            $this->assertSame($first->id, $exception->candidates[0]['id']);
        }

        $confirmed = $service->recordDirectSale('2026-12-18', 300_000, 'tunai', 'servis_langsung', null, $admin, true);
        $audit = DB::table('audit_logs')
            ->where('action', 'payment_similar_confirmed')
            ->where('entry_type', 'payment')
            ->where('entry_id', $confirmed->id)
            ->first();
        $this->assertNotNull($audit);

        $otherCategory = $service->recordDirectSale('2026-12-18', 300_000, 'tunai', 'penjualan_langsung', null, $admin, true);
        $this->assertSame('penjualan_langsung', $otherCategory->category);
        $this->assertSame(3, DB::table('payments')->whereNull('invoice_id')->count());
    }
}
