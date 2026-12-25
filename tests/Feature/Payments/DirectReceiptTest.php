<?php

namespace Tests\Feature\Payments;

use App\Models\Document;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DirectReceiptTest extends TestCase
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
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function directPayload(array $overrides = []): array
    {
        return array_merge([
            'issued_on' => '2026-12-25',
            'payer_name' => 'Budi Santoso',
            'client_id' => null,
            'category' => 'servis_langsung',
            'method' => 'tunai',
            'subject' => 'Perbaikan laptop',
            'notes' => '',
            'discount' => '0',
            'items' => [
                [
                    'type' => 'jasa',
                    'description' => 'Servis laptop',
                    'qty' => '1',
                    'unit' => 'unit',
                    'unit_price' => '300000',
                ],
            ],
        ], $overrides);
    }

    public function test_kwitansi_langsung_beritem_membuat_tepat_satu_pembayaran_saat_finalkan(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload());
        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();
        $response->assertRedirect("/dokumen/kwitansi/{$receipt->id}/ubah");
        $response->assertSessionHas('status', 'Draft kwitansi berhasil disimpan.');

        $this->assertSame('Draft', $receipt->status?->value);
        $this->assertNull($receipt->number);
        $this->assertSame(300_000, (int) $receipt->total);
        $this->assertNull($receipt->client_id);
        $this->assertNull($receipt->due_on);
        $this->assertNull($receipt->source_quote_id);
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('receipt_payments')->count());

        $detail = DB::table('receipt_details')->where('document_id', $receipt->id)->first();
        $this->assertNotNull($detail);
        $this->assertSame('Budi Santoso', $detail->payer_name);
        $this->assertSame('servis_langsung', $detail->category);
        $this->assertSame('tunai', $detail->method);

        $finalize = $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan");
        $finalize->assertRedirect("/dokumen/{$receipt->id}");
        $finalize->assertSessionHas('status', 'Kwitansi berhasil difinalkan.');

        $receipt->refresh();
        $this->assertSame('Terbit', $receipt->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);

        $payments = DB::table('payments')->get();
        $this->assertCount(1, $payments);
        $payment = $payments->first();
        $this->assertNull($payment->invoice_id);
        $this->assertNull($payment->reversal_of_id);
        $this->assertSame('servis_langsung', $payment->category);
        $this->assertSame(300_000, (int) $payment->amount);
        $this->assertSame('2026-12-25', (string) $payment->paid_on);
        $this->assertSame('tunai', $payment->method);
        $this->assertFalse((bool) $payment->is_overpayment);

        $this->assertSame(1, DB::table('receipt_payments')->where('receipt_id', $receipt->id)->count());
        $this->assertSame(
            (int) $payment->id,
            (int) DB::table('receipt_payments')->where('receipt_id', $receipt->id)->value('payment_id'),
        );
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $receipt->id)->count());

        $snapshot = json_decode((string) DB::table('document_snapshots')
            ->where('document_id', $receipt->id)
            ->orderByDesc('version')
            ->value('data'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Budi Santoso', $snapshot['receipt']['received_from']);
        $this->assertSame('servis_langsung', $snapshot['receipt']['category']);
        $this->assertSame('tunai', $snapshot['receipt']['method']);
        $this->assertSame(300_000, $snapshot['receipt']['amount']);
        $this->assertSame([(int) $payment->id], $snapshot['receipt']['payment_ids']);
        $this->assertSame('Bea meterai mengikuti ketentuan yang berlaku.', $snapshot['receipt']['stamp_note']);

        $show = $this->actingAs($admin)->get("/dokumen/{$receipt->id}");
        $show->assertOk()->assertInertia(function ($page): void {
            $props = $page->toArray()['props'];
            $this->assertSame('receipt', $props['document']['type']);
            $this->assertSame('Terbit', $props['document']['status']);
            $this->assertTrue($props['document']['can_cancel']);
            $this->assertFalse($props['document']['can_replace']);
            $this->assertSame('Budi Santoso', $props['document']['receipt_details']['payer_name']);
            $this->assertCount(1, $props['receipt_payments']);
            $this->assertSame('Servis langsung', $props['receipt_payments'][0]['label']);
            $this->assertSame(0, $props['payment_summary']['remaining']);
        });
    }

    public function test_menghapus_draft_kwitansi_langsung_tidak_membuat_pembayaran(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $delete = $this->actingAs($admin)->delete("/dokumen/kwitansi/{$receipt->id}");
        $delete->assertRedirect('/dokumen?tab=kwitansi');
        $delete->assertSessionHas('status', 'Draft kwitansi dihapus.');

        $this->assertNull(Document::query()->find($receipt->id));
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('receipt_payments')->count());
        $this->assertSame(0, DB::table('receipt_details')->where('document_id', $receipt->id)->count());
    }

    public function test_kwitansi_langsung_tanpa_item_memakai_nominal_dan_item_berdiskon_memakai_total(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload([
            'issued_on' => '2026-12-24',
            'subject' => 'Jual adaptor',
            'category' => 'penjualan_langsung',
            'method' => 'transfer',
            'items' => [],
            'amount' => '150000',
            'discount' => '0',
        ]))->assertRedirect();

        $first = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();
        $this->assertSame(150_000, (int) $first->total);

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$first->id}/finalkan")
            ->assertRedirect("/dokumen/{$first->id}");

        $firstPayment = DB::table('payments')->orderBy('id')->first();
        $this->assertNotNull($firstPayment);
        $this->assertSame(150_000, (int) $firstPayment->amount);
        $this->assertSame('penjualan_langsung', $firstPayment->category);
        $this->assertSame('2026-12-24', (string) $firstPayment->paid_on);

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload([
            'issued_on' => '2026-12-25',
            'subject' => 'Servis dan ganti part',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '200000'],
                ['type' => 'sparepart', 'description' => 'Part', 'qty' => '1', 'unit' => 'pcs', 'unit_price' => '100000'],
            ],
            'discount' => '50000',
        ]))->assertRedirect();

        $second = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();
        $this->assertSame(250_000, (int) $second->total);

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$second->id}/finalkan")
            ->assertRedirect("/dokumen/{$second->id}");

        $secondPayment = DB::table('payments')->orderByDesc('id')->first();
        $this->assertNotNull($secondPayment);
        $this->assertSame(250_000, (int) $secondPayment->amount);
        $this->assertSame('servis_langsung', $secondPayment->category);
        $this->assertSame(2, DB::table('payments')->count());
    }

    public function test_menyunting_draft_kwitansi_langsung_mengubah_total_dan_tanggal_pembayaran_dengan_version(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $update = $this->actingAs($admin)->put("/dokumen/kwitansi/{$receipt->id}", [
            'version' => 1,
            'issued_on' => '2026-12-24',
            'payer_name' => 'Budi Santoso',
            'client_id' => null,
            'category' => 'servis_langsung',
            'method' => 'transfer',
            'subject' => 'Servis laptop dan instalasi',
            'notes' => 'Catatan kwitansi',
            'discount' => '50000',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '300000'],
                ['type' => 'sparepart', 'description' => 'Part', 'qty' => '1', 'unit' => 'pcs', 'unit_price' => '150000'],
            ],
        ]);

        $update->assertRedirect("/dokumen/kwitansi/{$receipt->id}/ubah");
        $update->assertSessionHas('status', 'Draft kwitansi berhasil diperbarui.');

        $receipt->refresh();
        $this->assertSame(2, (int) $receipt->version);
        $this->assertSame('2026-12-24', $receipt->issued_on?->toDateString());
        $this->assertSame(400_000, (int) $receipt->total);
        $this->assertSame('Servis laptop dan instalasi', $receipt->subject);
        $this->assertSame('Catatan kwitansi', $receipt->notes);
        $this->assertSame('transfer', DB::table('receipt_details')->where('document_id', $receipt->id)->value('method'));
        $this->assertSame(0, DB::table('payments')->count());

        $stale = $this->actingAs($admin)->put("/dokumen/kwitansi/{$receipt->id}", [
            'version' => 1,
            'issued_on' => '2026-12-24',
            'payer_name' => 'Budi Santoso',
            'category' => 'servis_langsung',
            'method' => 'transfer',
            'subject' => 'Perubahan basi',
            'discount' => '0',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '300000'],
            ],
        ]);
        $stale->assertStatus(409);
        $stale->assertSessionHasErrors('version');
        $this->assertSame(2, (int) $receipt->fresh()?->version);

        $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");

        $payment = DB::table('payments')->first();
        $this->assertNotNull($payment);
        $this->assertSame(400_000, (int) $payment->amount);
        $this->assertSame('transfer', $payment->method);
        $this->assertSame('2026-12-24', (string) $payment->paid_on);
        $this->assertSame('Catatan kwitansi', $payment->notes);
    }

    public function test_renderer_gagal_tidak_meninggalkan_pembayaran_nomor_atau_snapshot(): void
    {
        $admin = $this->admin();

        $this->app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
        {
            public function render(array $payload): string
            {
                throw new RuntimeException('Renderer gagal.');
            }
        });

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $response = $this->actingAs($admin)->post("/dokumen/kwitansi/{$receipt->id}/finalkan");
        $response->assertSessionHasErrors('document');

        $receipt->refresh();
        $this->assertSame('Draft', $receipt->status?->value);
        $this->assertNull($receipt->number);
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('receipt_payments')->count());
        $this->assertSame(0, DB::table('document_snapshots')->where('document_id', $receipt->id)->count());
        $this->assertSame(
            0,
            DB::table('audit_logs')
                ->where('entry_type', 'document')
                ->where('entry_id', $receipt->id)
                ->where('action', 'finalized')
                ->count(),
        );
    }

    public function test_kwitansi_langsung_mirip_meminta_konfirmasi_sebelum_difinalkan(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $first = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();
        $this->actingAs($admin)->post("/dokumen/kwitansi/{$first->id}/finalkan")
            ->assertRedirect("/dokumen/{$first->id}");

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $second = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();

        $rejected = $this->actingAs($admin)->post("/dokumen/kwitansi/{$second->id}/finalkan");
        $rejected->assertSessionHasErrors('similar');
        $this->assertSame('Draft', $second->fresh()?->status?->value);
        $this->assertSame(1, DB::table('payments')->count());

        $confirmed = $this->actingAs($admin)->post("/dokumen/kwitansi/{$second->id}/finalkan", [
            'confirm_similar' => true,
        ]);
        $confirmed->assertRedirect("/dokumen/{$second->id}");
        $confirmed->assertSessionHas('status', 'Kwitansi berhasil difinalkan.');

        $second->refresh();
        $this->assertSame('Terbit', $second->status?->value);
        $this->assertSame('KW-002/VC/XII/2026', $second->number);
        $this->assertSame(2, DB::table('payments')->count());
        $this->assertSame(2, DB::table('receipt_payments')->count());
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('entry_type', 'payment')
                ->where('action', 'payment_similar_confirmed')
                ->count(),
        );
    }

    public function test_daftar_kwitansi_dan_halaman_ubah_memakai_receipt_form(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $edit = $this->actingAs($admin)->get("/dokumen/kwitansi/{$receipt->id}/ubah");
        $edit->assertOk()->assertInertia(function ($page): void {
            $props = $page->toArray()['props'];
            $this->assertSame('Documents/ReceiptForm', $page->toArray()['component']);
            $this->assertSame('direct', $props['document']['source']);
            $this->assertNull($props['document']['client_id']);
            $this->assertSame('Budi Santoso', $props['document']['receipt_details']['payer_name']);
            $this->assertSame('servis_langsung', $props['document']['receipt_details']['category']);
            $this->assertSame('tunai', $props['document']['receipt_details']['method']);
            $this->assertTrue($props['document']['can_finalize']);
            $this->assertCount(1, $props['document']['items']);
        });

        $genericEdit = $this->actingAs($admin)->get("/dokumen/{$receipt->id}/ubah");
        $genericEdit->assertOk()->assertInertia(function ($page): void {
            $this->assertSame('Documents/ReceiptForm', $page->toArray()['component']);
        });

        $index = $this->actingAs($admin)->get('/dokumen?tab=kwitansi&search=Budi');
        $index->assertOk()->assertInertia(function ($page): void {
            $props = $page->toArray()['props'];
            $this->assertSame('Documents/Index', $page->toArray()['component']);
            $this->assertSame(['penawaran' => 0, 'invoice' => 0, 'kwitansi' => 1], $props['counts']);
            $this->assertTrue($props['canCreate']);
            $this->assertCount(1, $props['documents']['data']);
            $row = $props['documents']['data'][0];
            $this->assertSame('receipt', $row['type']);
            $this->assertNull($row['client_id']);
            $this->assertSame('Budi Santoso', $row['client_name']);
            $this->assertSame('Draft', $row['display_number']);
            $this->assertSame(300_000, $row['total']);
        });
    }

    public function test_validasi_kwitansi_langsung_dan_akses_non_admin(): void
    {
        $admin = $this->admin();

        $missing = $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload([
            'payer_name' => '',
            'items' => [],
            'amount' => '',
        ]));
        $missing->assertSessionHasErrors(['payer_name', 'amount']);

        $this->actingAs($admin)->post('/dokumen/kwitansi', $this->directPayload())->assertRedirect();
        $receipt = Document::query()->where('type', 'receipt')->firstOrFail();

        $developer = $this->developer();
        $this->actingAs($developer)->get('/dokumen/kwitansi/baru')->assertForbidden();
        $this->actingAs($developer)->post('/dokumen/kwitansi', $this->directPayload())->assertForbidden();
        $this->actingAs($developer)->post("/dokumen/kwitansi/{$receipt->id}/finalkan")->assertForbidden();
        $this->actingAs($developer)->delete("/dokumen/kwitansi/{$receipt->id}")->assertForbidden();
        $this->assertSame('Draft', $receipt->fresh()?->status?->value);
        $this->assertSame(0, DB::table('payments')->count());
    }
}
