<?php

namespace Tests\Acceptance;

use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Portal\PortalTokenService;
use App\Services\Units\UnitService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class BrowserBoundaryAcceptanceTest extends AcceptanceTestCase
{
    public function test_halaman_admin_tidak_membocorkan_kunci_terlarang_dan_memuat_header_keamanan(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        $this->bindChannel();
        $this->activeTelegramUser(1001);
        [$client, $contact] = $this->clientWithContact('Bu Contoh');

        $scheduleRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule] = $this->createScheduleViaMessage($scheduleRaw, $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
        ]), 101);

        $category = ExpenseCategory::query()->where('name', 'sparepart')->firstOrFail();
        $this->actingAs($admin)->post('/pengeluaran', [
            'amount' => 250000,
            'category_id' => $category->id,
            'spent_on' => '2026-12-27',
            'item_name' => 'RAM uji',
            'status' => 'sudah_dibayar',
            'paid_on' => '2026-12-27',
        ])->assertRedirect();
        $expense = Expense::query()->latest('id')->firstOrFail();

        $this->bindRenderer();
        $draftInvoice = $this->createInvoiceDraft($admin, $client, $contact);
        $finalInvoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($finalInvoice, $admin);
        $this->postPayment($admin, $finalInvoice, ['amount' => '200000'])->assertRedirect();

        $this->actingAs($admin)->post('/dokumen/kwitansi', [
            'issued_on' => '2026-12-10',
            'payer_name' => 'Bu Contoh',
            'client_id' => $client->id,
            'category' => 'servis_langsung',
            'method' => 'tunai',
            'subject' => 'Servis laptop langsung',
            'amount' => 200000,
        ])->assertRedirect();

        $receipt = Document::query()
            ->where('type', 'receipt')
            ->orderByDesc('id')
            ->firstOrFail();

        $pages = [
            '/',
            '/beranda',
            '/klien',
            '/klien/baru',
            "/klien/{$client->id}",
            "/klien/{$client->id}/ubah",
            "/klien/{$client->id}/gabung",
            '/jadwal',
            '/jadwal/baru',
            "/jadwal/{$schedule->id}/ubah",
            '/pengeluaran',
            '/pengeluaran/baru',
            '/pengeluaran/kategori',
            "/pengeluaran/{$expense->id}/ubah",
            '/dokumen',
            '/dokumen/baru',
            '/dokumen/kwitansi/baru',
            "/dokumen/kwitansi/{$receipt->id}/ubah",
            "/dokumen/{$finalInvoice->id}",
            "/dokumen/{$draftInvoice->id}/ubah",
            '/piutang',
            '/rekap-kas',
            '/pengaturan',
            '/kontak/baru',
            "/kontak/{$contact->id}/ubah",
            '/perlu-ditinjau',
        ];

        foreach ($pages as $uri) {
            $response = $this->actingAs($admin)->get($uri);
            $response->assertOk();
            $this->assertSecurityHeaders($response, $uri);

            $page = $this->inertiaPage($response);
            $this->assertIsArray($page['props'] ?? null, "Props Inertia tidak ditemukan untuk {$uri}.");
            $allowMargin = ($page['component'] ?? null) === 'Documents/Show';

            if ($allowMargin) {
                $this->assertArrayHasKey('margin', $page['props']);
            }

            $this->assertNoForbiddenKeys($page['props'], $uri, '', $allowMargin);

            $decodedHtml = html_entity_decode((string) $response->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $htmlKeys = $this->forbiddenBrowserKeys();

            if ($allowMargin) {
                $htmlKeys = array_values(array_diff($htmlKeys, ['margin', 'cost', 'margin_percent']));
            }

            foreach ($htmlKeys as $key) {
                $pattern = '/"'.preg_quote($key, '/').'"\s*:/i';
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $decodedHtml,
                    "Kunci terlarang '{$key}' ditemukan di HTML {$uri}.",
                );
            }
        }

        $nonAdmin = $this->admin('developer@contoh.test', 'developer');
        $this->actingAs($nonAdmin)
            ->get("/dokumen/{$finalInvoice->id}")
            ->assertStatus(403);

        $snapshot = DB::table('document_snapshots')
            ->where('document_id', $finalInvoice->id)
            ->orderByDesc('version')
            ->first();

        $this->assertNotNull($snapshot);
        $snapshotData = json_decode((string) $snapshot->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNoForbiddenKeys($snapshotData, 'snapshot');

        $finalPdf = $this->actingAs($admin)->get("/dokumen/{$finalInvoice->id}/pdf");
        $finalPdf->assertOk();
        $this->assertSame('application/pdf', $finalPdf->headers->get('Content-Type'));
        $this->assertStringNotContainsString('margin', $finalPdf->streamedContent());

        $capturing = new class implements DocumentPdfRenderer
        {
            /** @var list<array<string, mixed>> */
            public array $payloads = [];

            public function render(array $payload): string
            {
                $this->payloads[] = $payload;

                return "%PDF-1.4\n% tanpa margin\n";
            }
        };
        $this->app->instance(DocumentPdfRenderer::class, $capturing);
        $this->flushRouteControllers();

        $draftPdf = $this->actingAs($admin)->get("/dokumen/{$draftInvoice->id}/pdf");
        $draftPdf->assertOk();
        $this->assertNotEmpty($capturing->payloads);
        $this->assertNoForbiddenKeys($capturing->payloads[0], 'pdf');
    }

    public function test_respons_admin_https_memuat_hsts(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get('https://localhost/beranda');

        $response->assertOk();
        $this->assertStringContainsString(
            'max-age=31536000',
            (string) $response->headers->get('Strict-Transport-Security'),
        );
    }

    public function test_portal_tidak_membocorkan_shared_props_admin_dan_memuat_header_keamanan(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        $this->bindChannel();
        $this->activeTelegramUser(1001);
        [$client, $contact] = $this->clientWithContact('Bu Contoh');

        $scheduleRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule] = $this->createScheduleViaMessage($scheduleRaw, $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
        ]), 101);

        $unit = app(UnitService::class)->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ], 'admin@contoh.test', 'admin');

        $this->bindRenderer();
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $tokens = app(PortalTokenService::class);
        $unitToken = $tokens->issueForUnit($unit, 'admin@contoh.test')['plain_token'];
        $scheduleToken = $tokens->issueForSchedule($schedule, 'admin@contoh.test')['plain_token'];

        $portalUris = [
            '/s/'.$unitToken,
            '/s/'.$scheduleToken,
        ];

        foreach ($portalUris as $uri) {
            $response = $this->actingAs($admin)->get($uri);
            $response->assertOk();
            $this->assertPortalSecurityHeaders($response, $uri);

            $page = $this->inertiaPage($response);
            $this->assertSame('Portal/Show', $page['component']);
            $this->assertSame(['errors', 'portal'], array_keys($page['props']));
            $this->assertArrayNotHasKey('auth', $page['props']);
            $this->assertArrayNotHasKey('nav', $page['props']);
            $this->assertArrayNotHasKey('bot', $page['props']);
            $this->assertNoForbiddenKeys($page['props'], $uri);

            $encodedProps = json_encode($page['props'], JSON_THROW_ON_ERROR);
            foreach (['auth', 'reviewCount', 'bot', 'health', 'password', 'remember_token', 'token_hash'] as $marker) {
                $this->assertStringNotContainsString($marker, $encodedProps, "Penanda '{$marker}' bocor di props {$uri}.");
            }

            $html = (string) $response->getContent();
            $decodedHtml = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->assertStringContainsString('Portal klien - VesaApp', $html);
            $this->assertStringNotContainsString('csrf-token', $html);
            $this->assertDoesNotMatchRegularExpression('/<script[^>]+src=["\']https?:/i', $html);

            foreach (['googletagmanager', 'google-analytics', 'facebook', 'hotjar', 'segment'] as $tracker) {
                $this->assertStringNotContainsStringIgnoringCase($tracker, $html, "Tracker '{$tracker}' ada di {$uri}.");
            }

            foreach ($this->forbiddenBrowserKeys() as $key) {
                $pattern = '/"'.preg_quote($key, '/').'"\s*:/i';
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $decodedHtml,
                    "Kunci terlarang '{$key}' ditemukan di HTML {$uri}.",
                );
            }
        }
    }

    private function inertiaPage(TestResponse $response): array
    {
        $page = $response->viewData('page');

        if (is_array($page)) {
            return $page;
        }

        $html = (string) $response->getContent();

        if (preg_match('/data-page="([^"]+)"/', $html, $matches) !== 1) {
            $this->fail('Halaman Inertia tidak ditemukan pada respons.');
        }

        $decoded = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertNoForbiddenKeys(array $value, string $uri, string $path = '', bool $allowMargin = false): void
    {
        foreach ($value as $key => $child) {
            $current = $path === '' ? (string) $key : $path.'.'.$key;
            $lowerKey = is_string($key) ? strtolower($key) : null;

            if ($allowMargin && $path === '' && $lowerKey === 'margin') {
                continue;
            }

            if ($lowerKey !== null && in_array($lowerKey, $this->forbiddenBrowserKeys(), true)) {
                $this->fail("Kunci terlarang '{$key}' ditemukan di props {$uri} pada {$current}.");
            }

            if (is_array($child)) {
                $this->assertNoForbiddenKeys($child, $uri, $current, $allowMargin);
            }
        }
    }

    private function assertPortalSecurityHeaders(TestResponse $response, string $uri): void
    {
        $this->assertNotEmpty(
            $response->headers->get('Content-Security-Policy'),
            "CSP tidak ada pada {$uri}.",
        );
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), "nosniff tidak ada pada {$uri}.");
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), "X-Frame-Options tidak sesuai pada {$uri}.");
        $this->assertSame(
            'no-referrer',
            $response->headers->get('Referrer-Policy'),
            "Referrer-Policy portal tidak sesuai pada {$uri}.",
        );
        $this->assertStringContainsString(
            'camera=()',
            (string) $response->headers->get('Permissions-Policy'),
            "Permissions-Policy tidak ada pada {$uri}.",
        );
        $this->assertSame(
            'noindex, nofollow',
            $response->headers->get('X-Robots-Tag'),
            "X-Robots-Tag tidak sesuai pada {$uri}.",
        );
        $this->assertStringContainsString(
            'no-store',
            (string) $response->headers->get('Cache-Control'),
            "Cache-Control no-store tidak ada pada {$uri}.",
        );
    }

    private function assertSecurityHeaders(TestResponse $response, string $uri): void
    {
        $this->assertNotEmpty(
            $response->headers->get('Content-Security-Policy'),
            "CSP tidak ada pada {$uri}.",
        );
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), "nosniff tidak ada pada {$uri}.");
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), "X-Frame-Options tidak sesuai pada {$uri}.");
        $this->assertSame(
            'strict-origin-when-cross-origin',
            $response->headers->get('Referrer-Policy'),
            "Referrer-Policy tidak sesuai pada {$uri}.",
        );
        $this->assertStringContainsString(
            'camera=()',
            (string) $response->headers->get('Permissions-Policy'),
            "Permissions-Policy tidak ada pada {$uri}.",
        );
    }
}
