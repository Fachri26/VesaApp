<?php

namespace Tests\Feature\Documents;

use App\Services\Documents\DocumentLabels;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Documents\Pdf\DompdfRenderer;
use App\Services\Documents\Pdf\PdfPayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PdfTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
    }

    public function test_invoice_contoh_dirender_a4_dengan_isi_lengkap_tanpa_ppn(): void
    {
        $this->assertSame('INVOICE', DocumentLabels::INVOICE_TITLE);
        $this->assertSame('Account Name', DocumentLabels::ACCOUNT_NAME);

        $builder = app(PdfPayloadBuilder::class);
        $view = $builder->build($this->invoiceSnapshot());

        $this->assertSame('Rp 375.000', $builder->build($this->invoiceSnapshot(['totals' => ['total' => 375_000]]))['totals']['total_text']);
        $this->assertSame('INVOICE', $view['title']);
        $this->assertSame('Rp 600.000', $view['totals']['subtotal_text']);
        $this->assertSame('Rp 575.000', $view['totals']['total_text']);
        $this->assertSame('Rp 375.000', $view['payment_summary']['remaining_text']);

        $renderer = app(DocumentPdfRenderer::class);
        $this->assertInstanceOf(DompdfRenderer::class, $renderer);

        $pdf = $renderer->render($view);
        $this->assertStringStartsWith('%PDF-', $pdf);

        [$width, $height] = $this->mediaBox($pdf);
        $this->assertEqualsWithDelta(595.28, $width, 1.0);
        $this->assertEqualsWithDelta(841.89, $height, 1.0);

        $text = $this->normalize($this->pdfText($pdf));

        foreach ([
            'INVOICE',
            '094/VC/XII/2026',
            '21 Desember 2026',
            'Jatuh tempo : 28 Desember 2026',
            'PT Contoh Sejahtera',
            'Up. Ibu Dewi',
            'Account Name',
            'Nama Pemilik Rekening',
            'Bank : Bank Contoh',
            'Nomor Rekening : 000.00.0000.000.0',
            'Perihal : Servis dan penggantian suku cadang',
            'Lokasi pekerjaan : Kantor PT Contoh Sejahtera, Jakarta Selatan',
            'Servis dan penggantian baterai decoder CCTV',
            'Keyboard laptop Lenovo Ideapad 3 beserta pemasangan',
            'Kabel power adaptor Dell',
            '1 unit',
            'Rp 225.000',
            'Rp 350.000',
            'Rp 25.000',
            'Subtotal Rp 600.000',
            'Diskon - Rp 25.000',
            'TOTAL Rp 575.000',
            'DP 18 Des 2026 - Rp 200.000',
            'SISA TAGIHAN Rp 375.000',
            'Lima ratus tujuh puluh lima ribu rupiah',
            'Pembayaran paling lambat pada tanggal jatuh tempo.',
            'Garansi servis 30 hari. Software tidak termasuk garansi.',
        ] as $needle) {
            $this->assertStringContainsString($needle, $text, "Teks PDF tidak memuat: {$needle}");
        }

        $this->assertStringNotContainsString('PPN', $text);
        $this->assertStringNotContainsString('Harga di luar PPN', $text);
        $this->assertStringNotContainsString('Dokumen contoh', $text);
    }

    public function test_invoice_lunas_memuat_tanda_lunas(): void
    {
        $builder = app(PdfPayloadBuilder::class);
        $snapshot = $this->invoiceSnapshot([
            'document' => ['status' => 'Lunas'],
            'payments' => [
                ['paid_on' => '2026-12-18', 'amount' => 200_000, 'method' => 'transfer', 'kind' => 'dp'],
                ['paid_on' => '2026-12-28', 'amount' => 375_000, 'method' => 'tunai', 'kind' => 'pelunasan'],
            ],
            'payment_summary' => ['net' => 575_000, 'remaining' => 0],
        ]);

        $pdf = app(DocumentPdfRenderer::class)->render($builder->build($snapshot));
        $text = $this->normalize($this->pdfText($pdf));

        $this->assertStringContainsString('LUNAS', $text);
        $this->assertStringContainsString('DP 18 Des 2026 - Rp 200.000', $text);
        $this->assertStringContainsString('Pelunasan 28 Des 2026 - Rp 375.000', $text);
        $this->assertStringContainsString('SISA TAGIHAN Rp 0', $text);
        $this->assertStringNotContainsString('DRAFT', $text);
    }

    public function test_kwitansi_a5_mendatar_dan_penawaran_a4_tanpa_query_database_atau_menulis_berkas(): void
    {
        $builder = app(PdfPayloadBuilder::class);
        $renderer = app(DocumentPdfRenderer::class);

        $receiptSnapshot = $this->receiptSnapshot();
        $quoteSnapshot = $this->quoteSnapshot();

        $originalDefault = config('database.default');
        config(['database.default' => 'koneksi_tidak_ada']);

        try {
            $receiptPdf = $renderer->render($builder->build($receiptSnapshot));
            $quotePdf = $renderer->render($builder->build($quoteSnapshot));
            $invoicePdf = $renderer->render($builder->build($this->invoiceSnapshot()));
        } finally {
            config(['database.default' => $originalDefault]);
        }

        $this->assertStringStartsWith('%PDF-', $receiptPdf);
        $this->assertStringStartsWith('%PDF-', $quotePdf);
        $this->assertStringStartsWith('%PDF-', $invoicePdf);

        [$rw, $rh] = $this->mediaBox($receiptPdf);
        $this->assertEqualsWithDelta(595.0, $rw, 1.0);
        $this->assertEqualsWithDelta(420.0, $rh, 1.0);

        [$qw, $qh] = $this->mediaBox($quotePdf);
        $this->assertEqualsWithDelta(595.28, $qw, 1.0);
        $this->assertEqualsWithDelta(841.89, $qh, 1.0);

        $receiptText = $this->normalize($this->pdfText($receiptPdf));
        foreach ([
            'KWITANSI',
            'NO. 031/VC/XII/2026',
            'Sudah terima dari : PT Contoh Sejahtera',
            'Banyaknya uang : Tiga ratus tujuh puluh lima ribu rupiah',
            'Untuk Pembayaran :',
            'Pelunasan Invoice No. 094/VC/XII/2026',
            'Sisa tagihan setelah DP Rp 200.000 tanggal 18 Des 2026',
            'Metode Pembayaran : Transfer',
            'Referensi Invoice : 094/VC/XII/2026',
            'Jumlah : Rp 375.000',
            'Note : Software tidak termasuk dalam garansi',
            'Bea meterai mengikuti ketentuan yang berlaku.',
            'Jakarta, 28 Desember 2026',
            'Bank : Bank Contoh',
            'Nomor Rekening : 000.00.0000.000.0',
            'a.n. : Nama Pemilik Rekening',
        ] as $needle) {
            $this->assertStringContainsString($needle, $receiptText, "Teks kwitansi tidak memuat: {$needle}");
        }

        $quoteText = $this->normalize($this->pdfText($quotePdf));
        foreach ([
            'PENAWARAN',
            'Jakarta, 21 Desember 2026',
            'Nomor : 012/VC/XII/2026',
            'Lampiran : -',
            'Perihal : Penawaran pemasangan CCTV 2 titik',
            'Kepada Yth.',
            'PT Contoh Sejahtera',
            'Up. Ibu Dewi',
            'Dengan hormat,',
            'Biaya pemasangan CCTV dan instalasi jaringan listrik 2 titik',
            'Rp 1.050.000',
            'Terbilang : Satu juta lima puluh ribu rupiah',
            'Penawaran berlaku sampai tanggal 4 Januari 2027.',
            'Estimasi pengerjaan 1 hari kerja.',
            'Pembayaran: DP 50% saat persetujuan, pelunasan setelah pekerjaan selesai.',
            'Garansi: Garansi pemasangan 30 hari.',
            'Hormat kami,',
            'Disetujui oleh,',
            'tanggal :',
        ] as $needle) {
            $this->assertStringContainsString($needle, $quoteText, "Teks penawaran tidak memuat: {$needle}");
        }

        $this->assertStringNotContainsString('Harga di luar PPN', $quoteText);
        $this->assertStringNotContainsString('PPN', $quoteText);
        $this->assertStringNotContainsString('Dokumen contoh', $quoteText);
        $this->assertStringNotContainsString('DRAFT', $quoteText);

        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(0, DB::table('document_snapshots')->count());
    }

    public function test_pratinjau_draft_memuat_tanda_air_draft_tanpa_snapshot_dan_aman_dari_html(): void
    {
        $builder = app(PdfPayloadBuilder::class);
        $renderer = app(DocumentPdfRenderer::class);

        $snapshot = $this->invoiceSnapshot([
            'document' => [
                'status' => 'Draft',
                'number' => null,
            ],
            'items' => [
                [
                    'description' => 'Servis <script>alert("xss")</script> & "kutip"',
                    'qty' => '1',
                    'unit' => 'unit',
                    'unit_price' => 100_000,
                    'amount' => 100_000,
                    'position' => 1,
                ],
            ],
            'profile' => [
                'stamp_path' => 'business-assets/tidak-ada.png',
                'signature_path' => 'business-assets/tidak-ada-juga.png',
                'logo_path' => 'https://contoh.test/logo.png',
            ],
        ]);
        $snapshot['watermark'] = null;

        $view = $builder->build($snapshot);
        $this->assertSame('DRAFT', $view['watermark']);

        $html = view('pdf.invoice', [
            'view' => $view,
            'assets' => ['logo' => null, 'stamp' => null, 'signature' => null],
            'margin' => '36pt 40pt 42pt 40pt',
        ])->render();
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('&lt;script&gt;alert', $html);

        $pdf = $renderer->render($view);
        $this->assertStringStartsWith('%PDF-', $pdf);

        $text = $this->normalize($this->pdfText($pdf));
        $this->assertStringContainsString('DRAFT', $text);
        $this->assertStringContainsString('Servis <script>alert("xss")</script> & "kutip"', $text);

        $this->assertSame(0, DB::table('document_snapshots')->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_stempel_yang_ada_di_disk_privat_disisipkan_dan_berkas_hilang_tidak_menggagalkan(): void
    {
        Storage::disk('private')->put(
            'business-assets/stempel-uji.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAACgAAAAoCAIAAAADnC86AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAMElEQVRYhe3NAQ0AAAQAMATRP4pYYtjsL/Cc7rhQJ6tYLBaLxWKxWCwWi8VisfhpvDq0AVRMfwL6AAAAAElFTkSuQmCC', true),
        );

        $builder = app(PdfPayloadBuilder::class);
        $renderer = app(DocumentPdfRenderer::class);

        $withStamp = $this->invoiceSnapshot([
            'profile' => [
                'stamp_path' => 'business-assets/stempel-uji.png',
                'signature_path' => 'business-assets/tidak-ada.png',
            ],
        ]);

        $pdf = $renderer->render($builder->build($withStamp));
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('/XObject', $pdf);

        $missing = $this->invoiceSnapshot([
            'profile' => [
                'stamp_path' => 'business-assets/hilang.png',
                'signature_path' => '../rahasia.png',
            ],
        ]);

        $fallbackPdf = $renderer->render($builder->build($missing));
        $this->assertStringStartsWith('%PDF-', $fallbackPdf);
        $this->assertStringNotContainsString('/XObject', $fallbackPdf);

        $this->assertSame(1, count(Storage::disk('private')->allFiles()));
    }

    public function test_kwitansi_stempel_di_atas_tanda_tangan_dengan_pusat_dan_stempel_lebih_besar(): void
    {
        $view = app(PdfPayloadBuilder::class)->build($this->receiptSnapshot());
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $dataUri = 'data:image/png;base64,'.base64_encode($png);

        $html = view('pdf.receipt', [
            'view' => $view,
            'assets' => ['logo' => null, 'stamp' => $dataUri, 'signature' => $dataUri],
            'margin' => '36pt 40pt 42pt 40pt',
        ])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        $area = $xpath->query('//td[contains(concat(" ", normalize-space(@class), " "), " receipt-bottom-right ")]//div[contains(concat(" ", normalize-space(@class), " "), " signature-area ")]');
        $this->assertNotFalse($area);
        $this->assertSame(1, $area->length);

        $classes = [];
        foreach ($xpath->query('.//img', $area->item(0)) ?: [] as $image) {
            $this->assertInstanceOf(\DOMElement::class, $image);
            $classes[] = trim($image->getAttribute('class'));
        }

        $this->assertSame(['signature', 'stamp'], $classes);

        $rules = [
            'img.stamp' => ['margin-left: -32pt;', 'top: -13pt;', 'max-height: 64pt;', 'max-width: 64pt;'],
            'img.signature' => ['margin-left: -27pt;', 'top: -8pt;', 'max-height: 54pt;', 'max-width: 54pt;'],
        ];

        foreach ($rules as $selector => $expected) {
            $pattern = '/\.receipt-bottom-right \.signature-area '.preg_quote($selector, '/').'\s*\{([^}]*)\}/s';
            $this->assertMatchesRegularExpression($pattern, $html);
            preg_match($pattern, $html, $matches);
            $rule = $matches[1];

            $this->assertStringContainsString('left: 50%;', $rule);

            foreach ($expected as $declaration) {
                $this->assertStringContainsString($declaration, $rule);
            }
        }
    }

    public function test_invoice_catatan_yang_sudah_termuat_di_garansi_tidak_dicetak_ganda(): void
    {
        $snapshot = $this->invoiceSnapshot([
            'document' => ['notes' => 'Software tidak termasuk garansi.'],
        ]);

        $pdf = app(DocumentPdfRenderer::class)->render(app(PdfPayloadBuilder::class)->build($snapshot));
        $text = $this->normalize($this->pdfText($pdf));

        $this->assertSame(1, substr_count($text, 'Software tidak termasuk garansi.'));
        $this->assertStringContainsString('Garansi servis 30 hari. Software tidak termasuk garansi.', $text);
    }

    public function test_invoice_banyak_item_mengulang_header_dan_ringkasan_tetap_utuh(): void
    {
        $items = [];
        for ($i = 1; $i <= 40; $i++) {
            $items[] = [
                'description' => 'Item uji nomor '.$i.' dengan uraian panjang untuk menguji pembungkusan baris pada tabel invoice agar tidak terpotong dan tetap rapi di halaman lanjutan',
                'qty' => '1',
                'unit' => 'unit',
                'unit_price' => 125_000,
                'amount' => 125_000,
                'position' => $i,
            ];
        }

        $snapshot = $this->invoiceSnapshot([
            'items' => $items,
            'totals' => [
                'subtotal' => 5_000_000,
                'discount' => 0,
                'total' => 5_000_000,
                'terbilang' => 'Lima juta rupiah',
            ],
        ]);
        $snapshot['payments'] = [];
        $snapshot['payment_summary'] = ['net' => 0, 'remaining' => 5_000_000];

        $pdf = app(DocumentPdfRenderer::class)->render(app(PdfPayloadBuilder::class)->build($snapshot));

        preg_match_all('/\/Type\s*\/Page\b/', $pdf, $matches);
        $pageCount = count($matches[0]);
        $this->assertGreaterThanOrEqual(2, $pageCount);

        $text = $this->normalize($this->pdfText($pdf));
        $this->assertSame($pageCount, substr_count($text, 'Harga satuan'));
        $this->assertStringContainsString('TOTAL Rp 5.000.000', $text);
        $this->assertStringContainsString('SISA TAGIHAN Rp 5.000.000', $text);
        $this->assertStringContainsString('stempel dan tanda tangan', $text);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invoiceSnapshot(array $overrides = []): array
    {
        $snapshot = [
            'schema_version' => 1,
            'captured_at' => '2026-12-21T10:00:00Z',
            'type' => 'invoice',
            'document' => [
                'id' => 1,
                'type' => 'invoice',
                'number' => '094/VC/XII/2026',
                'subject' => 'Servis dan penggantian suku cadang',
                'job_location' => 'Kantor PT Contoh Sejahtera, Jakarta Selatan',
                'issued_on' => '2026-12-21',
                'due_on' => '2026-12-28',
                'work_completed_on' => '2026-12-20',
                'status' => 'Terkirim',
                'payment_terms' => 'Pembayaran paling lambat pada tanggal jatuh tempo.',
                'warranty' => 'Garansi servis 30 hari. Software tidak termasuk garansi.',
                'notes' => null,
                'estimated_days' => null,
                'client' => [
                    'name' => 'PT Contoh Sejahtera',
                    'address' => 'Jl. Contoh Raya No. 10, Jakarta Selatan',
                ],
                'contact' => [
                    'name' => 'Ibu Dewi',
                    'phone' => '0812-1111-2222',
                ],
            ],
            'items' => [
                [
                    'description' => 'Servis dan penggantian baterai decoder CCTV',
                    'qty' => '1',
                    'unit' => 'unit',
                    'unit_price' => 225_000,
                    'amount' => 225_000,
                    'position' => 1,
                ],
                [
                    'description' => 'Keyboard laptop Lenovo Ideapad 3 beserta pemasangan',
                    'qty' => '1',
                    'unit' => 'paket',
                    'unit_price' => 350_000,
                    'amount' => 350_000,
                    'position' => 2,
                ],
                [
                    'description' => 'Kabel power adaptor Dell',
                    'qty' => '1',
                    'unit' => 'pcs',
                    'unit_price' => 25_000,
                    'amount' => 25_000,
                    'position' => 3,
                ],
            ],
            'totals' => [
                'subtotal' => 600_000,
                'discount' => 25_000,
                'tax_percent' => '0',
                'tax' => 0,
                'total' => 575_000,
                'terbilang' => 'Lima ratus tujuh puluh lima ribu rupiah',
            ],
            'profile' => [
                'name' => 'VESA COMPUTER',
                'address' => 'Jl. Contoh No. 1, Jakarta Selatan 12345',
                'phone' => '0812-0000-0000',
                'email' => 'vesacontoh@example.com',
                'bank_account' => "Bank Contoh\n000.00.0000.000.0\nNama Pemilik Rekening",
                'default_payment_terms' => 'Syarat baku usaha.',
                'default_warranty' => 'Garansi baku usaha.',
                'default_notes' => 'Software tidak termasuk garansi.',
                'logo_path' => null,
                'stamp_path' => null,
                'signature_path' => null,
            ],
            'payments' => [
                [
                    'paid_on' => '2026-12-18',
                    'amount' => 200_000,
                    'method' => 'transfer',
                    'kind' => 'dp',
                    'label' => 'DP',
                ],
            ],
            'payment_summary' => [
                'net' => 200_000,
                'remaining' => 375_000,
            ],
            'watermark' => null,
        ];

        return array_replace_recursive($snapshot, $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptSnapshot(): array
    {
        return [
            'schema_version' => 1,
            'captured_at' => '2026-12-28T10:00:00Z',
            'type' => 'receipt',
            'document' => [
                'number' => '031/VC/XII/2026',
                'issued_on' => '2026-12-28',
                'status' => 'Terbit',
                'client' => [
                    'name' => 'PT Contoh Sejahtera',
                    'address' => 'Jl. Contoh Raya No. 10, Jakarta Selatan',
                ],
                'contact' => ['name' => 'Ibu Dewi', 'phone' => '0812-1111-2222'],
            ],
            'items' => [],
            'totals' => [
                'subtotal' => 375_000,
                'discount' => 0,
                'tax_percent' => '0',
                'tax' => 0,
                'total' => 375_000,
                'terbilang' => 'Tiga ratus tujuh puluh lima ribu rupiah',
            ],
            'profile' => [
                'name' => 'VESA COMPUTER',
                'address' => 'Jl. Contoh No. 1, Jakarta Selatan 12345',
                'phone' => '0812-0000-0000',
                'email' => 'vesacontoh@example.com',
                'bank_account' => "Bank Contoh\n000.00.0000.000.0\nNama Pemilik Rekening",
                'default_payment_terms' => null,
                'default_warranty' => null,
                'default_notes' => 'Software tidak termasuk dalam garansi',
                'logo_path' => null,
                'stamp_path' => null,
                'signature_path' => null,
            ],
            'payments' => [],
            'payment_summary' => ['net' => 375_000, 'remaining' => 0],
            'receipt' => [
                'received_from' => 'PT Contoh Sejahtera',
                'purpose' => 'Pelunasan Invoice No. 094/VC/XII/2026',
                'detail_lines' => ['Sisa tagihan setelah DP Rp 200.000 tanggal 18 Des 2026'],
                'method' => 'transfer',
                'invoice_number' => '094/VC/XII/2026',
                'note' => 'Software tidak termasuk dalam garansi',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quoteSnapshot(): array
    {
        return [
            'schema_version' => 1,
            'captured_at' => '2026-12-21T10:00:00Z',
            'type' => 'quote',
            'document' => [
                'number' => '012/VC/XII/2026',
                'subject' => 'Penawaran pemasangan CCTV 2 titik',
                'job_location' => 'Kediaman Bapak Contoh, Jakarta Selatan',
                'issued_on' => '2026-12-21',
                'valid_until' => '2027-01-04',
                'estimated_days' => '1 hari kerja',
                'status' => 'Terkirim',
                'payment_terms' => 'DP 50% saat persetujuan, pelunasan setelah pekerjaan selesai.',
                'warranty' => 'Garansi pemasangan 30 hari.',
                'notes' => null,
                'client' => [
                    'name' => 'PT Contoh Sejahtera',
                    'address' => 'Jakarta Selatan',
                ],
                'contact' => ['name' => 'Ibu Dewi', 'phone' => '0812-1111-2222'],
            ],
            'items' => [
                [
                    'description' => 'Biaya pemasangan CCTV dan instalasi jaringan listrik 2 titik',
                    'qty' => '1',
                    'unit' => null,
                    'unit_price' => 500_000,
                    'amount' => 500_000,
                    'position' => 1,
                ],
                [
                    'description' => 'Kabel listrik',
                    'qty' => '1',
                    'unit' => null,
                    'unit_price' => 250_000,
                    'amount' => 250_000,
                    'position' => 2,
                ],
                [
                    'description' => 'Protektor kabel',
                    'qty' => '1',
                    'unit' => null,
                    'unit_price' => 270_000,
                    'amount' => 270_000,
                    'position' => 3,
                ],
                [
                    'description' => 'Stop kontak 2 pasang',
                    'qty' => '1',
                    'unit' => null,
                    'unit_price' => 30_000,
                    'amount' => 30_000,
                    'position' => 4,
                ],
            ],
            'totals' => [
                'subtotal' => 1_050_000,
                'discount' => 0,
                'tax_percent' => '0',
                'tax' => 0,
                'total' => 1_050_000,
                'terbilang' => 'Satu juta lima puluh ribu rupiah',
            ],
            'profile' => [
                'name' => 'VESA COMPUTER',
                'address' => 'Jl. Contoh No. 1, Jakarta Selatan 12345',
                'phone' => '0812-0000-0000',
                'email' => 'vesacontoh@example.com',
                'bank_account' => "Bank Contoh\n000.00.0000.000.0\nNama Pemilik Rekening",
                'default_payment_terms' => null,
                'default_warranty' => null,
                'default_notes' => null,
                'logo_path' => null,
                'stamp_path' => null,
                'signature_path' => null,
            ],
            'payments' => [],
            'payment_summary' => ['net' => 0, 'remaining' => 1_050_000],
        ];
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function mediaBox(string $pdf): array
    {
        $this->assertMatchesRegularExpression(
            '/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([0-9.]+)\s+([0-9.]+)\s*\]/',
            $pdf,
        );

        preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([0-9.]+)\s+([0-9.]+)\s*\]/', $pdf, $matches);

        return [(float) $matches[1], (float) $matches[2]];
    }

    private function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function pdfText(string $pdf): string
    {
        $text = [];

        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams) === false) {
            return '';
        }

        foreach ($streams[1] as $stream) {
            $decoded = @gzuncompress($stream);

            if ($decoded === false) {
                $decoded = @gzinflate($stream);
            }

            if (! is_string($decoded) || ! str_contains($decoded, 'BT')) {
                continue;
            }

            if (preg_match_all('/BT\b(.*?)\bET/s', $decoded, $blocks) === false) {
                continue;
            }

            foreach ($blocks[1] as $block) {
                $blockText = '';
                $length = strlen($block);
                $i = 0;

                while ($i < $length) {
                    if ($block[$i] !== '(') {
                        $i++;

                        continue;
                    }

                    $i++;
                    $raw = '';

                    while ($i < $length) {
                        $char = $block[$i];

                        if ($char === '\\') {
                            $next = $block[$i + 1] ?? '';
                            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\b", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\'];

                            if (isset($map[$next])) {
                                $raw .= $map[$next];
                                $i += 2;

                                continue;
                            }

                            if ($next >= '0' && $next <= '7') {
                                $octal = '';
                                $j = $i + 1;

                                while ($j < $length && strlen($octal) < 3 && $block[$j] >= '0' && $block[$j] <= '7') {
                                    $octal .= $block[$j];
                                    $j++;
                                }

                                $raw .= chr(octdec($octal));
                                $i = $j;

                                continue;
                            }

                            if ($next === "\n" || $next === "\r") {
                                $i += 2;

                                continue;
                            }

                            $raw .= $next;
                            $i += 2;

                            continue;
                        }

                        if ($char === ')') {
                            $i++;

                            break;
                        }

                        $raw .= $char;
                        $i++;
                    }

                    $blockText .= $this->decodePdfString($raw);
                }

                if ($blockText !== '') {
                    $text[] = $blockText;
                }
            }
        }

        return implode("\n", $text);
    }

    private function decodePdfString(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $length = strlen($raw);
        $evenNulls = 0;
        $pairs = intdiv($length, 2);

        if ($length % 2 === 0 && $pairs > 0) {
            for ($i = 0; $i < $length; $i += 2) {
                if ($raw[$i] === "\x00") {
                    $evenNulls++;
                }
            }

            if ($evenNulls === $pairs) {
                $converted = @mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE');

                if (is_string($converted)) {
                    return $converted;
                }
            }
        }

        return $raw;
    }
}
