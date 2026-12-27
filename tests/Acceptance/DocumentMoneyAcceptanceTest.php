<?php

namespace Tests\Acceptance;

use App\Models\BusinessProfile;
use App\Models\Document;
use App\Models\Payment;
use App\Services\Documents\Pdf\DompdfRenderer;
use App\Services\Documents\Pdf\PdfPayloadBuilder;
use App\Services\Documents\SnapshotBuilder;
use App\Services\Documents\Terbilang;
use App\Services\Payments\PaymentService;
use App\Services\Reports\ReceivableService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class DocumentMoneyAcceptanceTest extends AcceptanceTestCase
{
    public function test_dp_pelunasan_dan_kwitansi_pelunasan_menghitung_pemasukan_sekali(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer();

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->assertSame(575_000, $invoice->total);

        $this->finalizeInvoice($invoice, $admin);
        $this->assertSame('Terkirim', $invoice->status->value);

        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-18',
            'amount' => '200000',
            'method' => 'transfer',
        ])->assertRedirect();

        $invoice->refresh();
        $this->assertSame('Dibayar sebagian', $invoice->status->value);
        $dp = Payment::query()->where('amount', 200_000)->firstOrFail();

        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-25',
            'amount' => '375000',
            'method' => 'tunai',
        ])->assertRedirect();

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status->value);
        $settlement = Payment::query()->where('amount', 375_000)->firstOrFail();

        $this->assertDatabaseCount('payments', 2);
        $this->assertSame(575_000, (int) $dp->amount + (int) $settlement->amount);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'invoice_id' => $invoice->id,
            'payment_ids' => [$settlement->id],
            'issued_on' => '2026-12-26',
            'subject' => 'Pelunasan pembayaran invoice',
        ])->assertRedirect();

        $receipt = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();
        $this->assertSame(375_000, $receipt->total);

        $this->actingAs($admin)
            ->post("/dokumen/kwitansi/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");

        $receipt->refresh();
        $this->assertSame('Terbit', $receipt->status->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);

        $this->assertDatabaseCount('payments', 2);
        $this->assertSame(1, DB::table('receipt_payments')
            ->where('receipt_id', $receipt->id)
            ->where('payment_id', $settlement->id)
            ->count());

        foreach (Payment::query()->get() as $payment) {
            $this->assertIsInt($payment->amount);
        }

        $this->assertIsInt($invoice->total);
        $this->assertIsInt($receipt->total);
        $this->assertIsInt((int) $receipt->version);

        $this->actingAs($admin)
            ->get('/rekap-kas?bulan=2026-12')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('CashReport/Index')
                    ->where('report.income', '575000')
                    ->where('report.expense', '0')
                    ->where('report.net', '575000')
                    ->where('report.payment_count', 2);
            });

        $this->actingAs($admin)
            ->get('/piutang')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Receivables/Index')
                    ->where('summary.count', 0)
                    ->where('summary.total', '0');
            });
    }

    public function test_umur_piutang_kelompok_nol_tujuh_delapan_tiga_puluh_dan_lebih_tiga_puluh(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer();

        $cases = [
            '2026-12-27' => ['days' => 0, 'bucket' => '0-7'],
            '2026-12-20' => ['days' => 7, 'bucket' => '0-7'],
            '2026-12-19' => ['days' => 8, 'bucket' => '8-30'],
            '2026-11-27' => ['days' => 30, 'bucket' => '8-30'],
            '2026-11-26' => ['days' => 31, 'bucket' => '>30'],
        ];

        foreach (array_keys($cases) as $issuedOn) {
            $document = $this->createInvoiceDraft($admin, $client, $contact, [
                'issued_on' => $issuedOn,
                'due_on' => $issuedOn,
                'subject' => 'Servis umur '.$issuedOn,
            ]);
            $this->finalizeInvoice($document, $admin);
            $this->assertSame('Terkirim', $document->status->value);
        }

        $service = app(ReceivableService::class);
        $buckets = $service->agingBuckets();

        $this->assertSame(2, $buckets['0-7']['count']);
        $this->assertSame(1_150_000, $buckets['0-7']['total']);
        $this->assertSame(2, $buckets['8-30']['count']);
        $this->assertSame(1_150_000, $buckets['8-30']['total']);
        $this->assertSame(1, $buckets['>30']['count']);
        $this->assertSame(575_000, $buckets['>30']['total']);

        $rows = collect($service->invoices()->items())->keyBy(static fn ($row): string => (string) $row->issuedOn);

        foreach ($cases as $issuedOn => $expected) {
            $this->assertTrue($rows->has($issuedOn), "Baris piutang {$issuedOn} tidak ditemukan.");
            $row = $rows->get($issuedOn);
            $this->assertSame($expected['days'], $row->ageDays);
            $this->assertSame($expected['bucket'], $row->bucket);
            $this->assertSame(575_000, $row->remaining);
        }

        $this->actingAs($admin)
            ->get('/piutang')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Receivables/Index')
                    ->where('summary.count', 5)
                    ->where('summary.total', '2875000')
                    ->where('summary.buckets.0-7.count', 2)
                    ->where('summary.buckets.8-30.count', 2)
                    ->where('summary.buckets.>30.count', 1);
            });
    }

    public function test_unduhan_berulang_pdf_final_identik(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer();

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $first = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/pdf")->assertOk();
        $second = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/pdf")->assertOk();

        $firstBytes = $first->streamedContent();
        $secondBytes = $second->streamedContent();

        $this->assertStringStartsWith('%PDF-', $firstBytes);
        $this->assertSame($firstBytes, $secondBytes);
        $this->assertSame('application/pdf', $first->headers->get('Content-Type'));

        $versioned = $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}/versi/{$invoice->version}/pdf")
            ->assertOk();

        $this->assertSame($firstBytes, $versioned->streamedContent());
    }

    public function test_kegagalan_pdf_mempertahankan_draft_tanpa_memakai_nomor(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer(static function (): void {
            throw new RuntimeException('Renderer PDF gagal disengaja.');
        });

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame('Draft', $invoice->status->value);
        $this->assertNull($invoice->number);
        $this->assertSame(1, $invoice->version);
        $this->assertDatabaseCount('document_snapshots', 0);
        $this->assertDatabaseCount('document_counters', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('documents/final'));

        $this->bindRenderer();
        $this->flushRouteControllers();
        $this->finalizeInvoice($invoice, $admin);

        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertSame('Terkirim', $invoice->status->value);
    }

    public function test_dua_puluh_finalisasi_paralel_menghasilkan_dua_puluh_nomor_unik(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $clientId = $this->directClient();
        $documentIds = [];

        for ($i = 0; $i < 20; $i++) {
            $documentIds[] = $this->directInvoiceDraft($clientId, 100_000);
        }

        $storageRoot = Storage::disk('private')->path('');
        $startAt = microtime(true) + 1.5;
        $processes = [];

        foreach ($documentIds as $documentId) {
            $processes[] = $this->startFinalizeChild($documentId, $storageRoot, $startAt);
        }

        $results = $this->collectChildren($processes);
        $numbers = array_map(static fn (array $row): string => (string) $row['number'], $results);

        $this->assertCount(20, $results);
        $this->assertCount(20, array_unique($numbers), 'Nomor ganda: '.implode(', ', $numbers));

        foreach ($results as $row) {
            $this->assertFalse($row['already']);
            $this->assertSame('Terkirim', $row['status']);
        }

        $this->assertSame(20, DB::table('documents')->whereNotNull('number')->count());
        $this->assertSame(20, DB::table('document_snapshots')->count());
    }

    public function test_dua_kwintansi_paralel_dari_pembayaran_invoice_menghasilkan_satu_kwitansi(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer();

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-18',
            'amount' => '200000',
            'method' => 'transfer',
        ])->assertRedirect();

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');
        $storageRoot = Storage::disk('private')->path('');

        DB::beginTransaction();

        try {
            $this->lockPayment($paymentId);
            $readyDir = $this->acceptanceTempDir('vesa-lock');
            $readyFiles = [
                $readyDir.DIRECTORY_SEPARATOR.'child-1.ready',
                $readyDir.DIRECTORY_SEPARATOR.'child-2.ready',
            ];
            $startAt = microtime(true) + 0.5;
            $processes = [];

            foreach ($readyFiles as $readyFile) {
                $processes[] = $this->startPaymentLockChild([
                    'operation' => 'receipt_from_payments',
                    'invoice_id' => (int) $invoice->id,
                    'payment_id' => $paymentId,
                    'issued_on' => '2026-12-25',
                    'start_at' => $startAt,
                    'ready_file' => $readyFile,
                    'storage_root' => $storageRoot,
                ]);
            }

            $this->waitForReadyFiles($readyFiles);
            usleep(250_000);

            foreach ($processes as [$process]) {
                $this->assertTrue(proc_get_status($process)['running'], 'Child seharusnya menunggu advisory lock pembayaran.');
            }

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        $results = $this->collectChildren($processes);
        $successes = array_values(array_filter($results, static fn (array $row): bool => (bool) $row['ok']));
        $failures = array_values(array_filter($results, static fn (array $row): bool => ! $row['ok']));

        $this->assertCount(1, $successes);
        $this->assertCount(1, $failures);
        $this->assertSame(ValidationException::class, $failures[0]['error_class']);
        $this->assertArrayHasKey('payment_ids', $failures[0]['errors']);
        $this->assertSame(1, Document::query()->where('type', 'receipt')->count());
        $this->assertSame(1, DB::table('receipt_payments')->count());
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());
    }

    public function test_dua_kwintansi_paralel_dari_pembayaran_langsung_tanpa_invoice_menghasilkan_satu_kwitansi(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        $this->bindRenderer();

        $payment = app(PaymentService::class)->recordDirectSale(
            '2026-12-18',
            300_000,
            'tunai',
            'servis_langsung',
            'Servis laptop',
            $admin,
        );

        $this->assertNull($payment->invoice_id);

        $paymentId = (int) $payment->id;
        $storageRoot = Storage::disk('private')->path('');
        $draft = [
            'type' => 'receipt',
            'payment_ids' => [$paymentId],
            'issued_on' => '2026-12-25',
            'subject' => 'Servis laptop',
            'payer_name' => 'Budi Santoso',
            'category' => 'servis_langsung',
            'method' => 'tunai',
        ];

        DB::beginTransaction();

        try {
            $this->lockPayment($paymentId);
            $readyDir = $this->acceptanceTempDir('vesa-lock');
            $readyFiles = [
                $readyDir.DIRECTORY_SEPARATOR.'child-1.ready',
                $readyDir.DIRECTORY_SEPARATOR.'child-2.ready',
            ];
            $startAt = microtime(true) + 0.5;
            $processes = [];

            foreach ($readyFiles as $readyFile) {
                $processes[] = $this->startPaymentLockChild([
                    'operation' => 'receipt_from_direct_payment',
                    'draft' => $draft,
                    'start_at' => $startAt,
                    'ready_file' => $readyFile,
                    'storage_root' => $storageRoot,
                ]);
            }

            $this->waitForReadyFiles($readyFiles);
            usleep(250_000);

            foreach ($processes as [$process]) {
                $this->assertTrue(proc_get_status($process)['running'], 'Child seharusnya menunggu advisory lock pembayaran.');
            }

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        $results = $this->collectChildren($processes);
        $successes = array_values(array_filter($results, static fn (array $row): bool => (bool) $row['ok']));
        $failures = array_values(array_filter($results, static fn (array $row): bool => ! $row['ok']));

        $this->assertCount(1, $successes);
        $this->assertCount(1, $failures);
        $this->assertSame(ValidationException::class, $failures[0]['error_class']);
        $this->assertArrayHasKey('payment_ids', $failures[0]['errors']);
        $this->assertSame(1, Document::query()->where('type', 'receipt')->count());
        $this->assertSame(1, DB::table('receipt_payments')->count());
        $this->assertSame(1, DB::table('payments')->count());
    }

    public function test_pembuatan_kwitansi_menunggu_pembalik_pembayaran_dan_menolak_pembayaran_yang_dibalik(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer();

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-18',
            'amount' => '200000',
            'method' => 'transfer',
        ])->assertRedirect();

        $paymentId = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');
        $storageRoot = Storage::disk('private')->path('');

        DB::beginTransaction();

        try {
            app(PaymentService::class)->reverse(
                $paymentId,
                'Pembayaran dikembalikan ke klien',
                $admin,
            );

            $readyFile = $this->acceptanceTempDir('vesa-lock').DIRECTORY_SEPARATOR.'child.ready';
            $startAt = microtime(true) + 0.5;
            $processes = [
                $this->startPaymentLockChild([
                    'operation' => 'receipt_from_payments',
                    'invoice_id' => (int) $invoice->id,
                    'payment_id' => $paymentId,
                    'issued_on' => '2026-12-25',
                    'start_at' => $startAt,
                    'ready_file' => $readyFile,
                    'storage_root' => $storageRoot,
                ]),
            ];

            $this->waitForReadyFiles([$readyFile]);
            usleep(250_000);
            $this->assertTrue(
                proc_get_status($processes[0][0])['running'],
                'Child seharusnya menunggu advisory lock pembayaran yang dipegang transaksi pembalik.',
            );

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        $results = $this->collectChildren($processes);
        $this->assertFalse($results[0]['ok']);
        $this->assertSame(ValidationException::class, $results[0]['error_class']);
        $this->assertArrayHasKey('payment_ids', $results[0]['errors']);
        $this->assertStringContainsString('sudah dibalik', (string) $results[0]['errors']['payment_ids'][0]);
        $this->assertSame(0, Document::query()->where('type', 'receipt')->count());
        $this->assertSame(1, DB::table('payments')->where('reversal_of_id', $paymentId)->count());
    }

    public function test_terbilang_contoh_angka(): void
    {
        $terbilang = new Terbilang;

        $cases = [
            0 => 'nol rupiah',
            11 => 'Sebelas rupiah',
            100 => 'Seratus rupiah',
            1_000 => 'Seribu rupiah',
            2_026 => 'Dua ribu dua puluh enam rupiah',
            200_000 => 'Dua ratus ribu rupiah',
            250_000 => 'Dua ratus lima puluh ribu rupiah',
            575_000 => 'Lima ratus tujuh puluh lima ribu rupiah',
            1_500_000 => 'Satu juta lima ratus ribu rupiah',
            1_000_000_000 => 'Satu miliar rupiah',
        ];

        foreach ($cases as $amount => $expected) {
            $this->assertSame($expected, $terbilang->toRupiah($amount));
        }
    }

    public function test_stempel_dan_tanda_tangan_berada_di_area_gambar_terpisah_dari_teks(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $stampPath = 'business-assets/'.str_repeat('c', 64).'.png';
        $signaturePath = 'business-assets/'.str_repeat('d', 64).'.png';
        Storage::disk('private')->put($stampPath, $png);
        Storage::disk('private')->put($signaturePath, $png);

        $profile = BusinessProfile::query()->findOrFail(1);
        $profile->forceFill([
            'name' => 'VesaComputer Uji',
            'stamp_path' => $stampPath,
            'signature_path' => $signaturePath,
        ])->save();

        $this->bindRenderer();
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $snapshot = app(SnapshotBuilder::class)->build((int) $invoice->id);
        $view = app(PdfPayloadBuilder::class)->build($snapshot);

        $this->assertSame('Lima ratus tujuh puluh lima ribu rupiah', $view['totals']['terbilang']);

        $dataUri = 'data:image/png;base64,'.base64_encode($png);
        $html = view('pdf.invoice', [
            'view' => $view,
            'assets' => [
                'logo' => null,
                'stamp' => $dataUri,
                'signature' => $dataUri,
            ],
            'margin' => '36pt 40pt 42pt 40pt',
        ])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        $areas = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " signature-area ")]');
        $this->assertNotFalse($areas);
        $this->assertGreaterThanOrEqual(1, $areas->length);

        foreach (['stamp', 'signature'] as $class) {
            $images = $xpath->query('//img[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]');
            $this->assertNotFalse($images);
            $this->assertSame(1, $images->length, "Gambar {$class} tidak ditemukan tepat satu kali.");

            $image = $images->item(0);
            $this->assertNotNull($image);

            $insideSignatureArea = false;
            $insideTextBlock = false;

            for ($node = $image->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
                $class = ' '.$node->getAttribute('class').' ';

                if (str_contains($class, ' signature-area ')) {
                    $insideSignatureArea = true;
                }

                foreach (['terbilang', 'bank-info', 'items', 'subject-table', 'receipt-body'] as $textClass) {
                    if (str_contains($class, ' '.$textClass.' ')) {
                        $insideTextBlock = true;
                    }
                }
            }

            $this->assertTrue($insideSignatureArea, "Gambar {$class} harus berada di dalam signature-area.");
            $this->assertFalse($insideTextBlock, "Gambar {$class} tidak boleh berada di blok teks.");
        }

        $pdf = (new DompdfRenderer)->render($view);
        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    private function lockPayment(int $paymentId): void
    {
        DB::selectOne(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            ['payment:'.$paymentId],
        );
    }

    /**
     * @param  list<string>  $readyFiles
     */
    private function waitForReadyFiles(array $readyFiles): void
    {
        $deadline = microtime(true) + 15.0;

        while (microtime(true) < $deadline) {
            $allReady = true;

            foreach ($readyFiles as $readyFile) {
                if (! is_file($readyFile)) {
                    $allReady = false;
                    break;
                }
            }

            if ($allReady) {
                return;
            }

            usleep(50_000);
        }

        $this->fail('Child tidak mencapai titik siap sebelum batas waktu.');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startPaymentLockChild(array $overrides): array
    {
        $payload = json_encode(array_merge([
            'env' => $this->childEnv(),
            'test_now' => Carbon::getTestNow()?->toIso8601String(),
            'actor' => 'admin@contoh.test',
        ], $overrides), JSON_THROW_ON_ERROR);

        $script = base_path('tests/Support/payment-lock-child.php');
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script, $payload],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            null,
            ['bypass_shell' => true],
        );

        $this->assertIsResource($process);
        fclose($pipes[0]);

        return [$process, $pipes];
    }
}
