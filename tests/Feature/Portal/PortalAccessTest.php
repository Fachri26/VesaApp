<?php

namespace Tests\Feature\Portal;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Enums\UnitStatus;
use App\Models\AccessToken;
use App\Models\Client;
use App\Models\Document;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Portal\PortalTokenService;
use App\Services\Units\UnitNoteService;
use App\Services\Units\UnitService;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PortalAccessTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_KEYS = [
        'password',
        'remember_token',
        'token',
        'token_hash',
        'secret',
        'api_key',
        'cost',
        'margin',
        'margin_percent',
        'snapshots',
        'raw_text',
        'masked_text',
        'expenses',
        'amount',
        'total',
        'subtotal',
        'discount',
        'tax_percent',
        'modal',
        'laba',
        'profit',
        'settings',
        'audit_logs',
        'parse_results',
        'pesan_masuk',
        'phone',
        'email',
        'client',
        'contact',
        'contacts',
        'unit_id',
        'schedule_id',
        'client_id',
        'expires_at',
        'revoked_at',
        'last_accessed_at',
    ];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_token_unit_menampilkan_halaman_portal_terisolasi_dengan_data_whitelist(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $client = Client::factory()->create(['name' => 'Klien Portal Rahasia']);
        $otherClient = Client::factory()->create(['name' => 'Klien Lain Portal']);
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        app(UnitNoteService::class)->addNote($unit, 'CATATAN-INTERNAL-RAHASIA', false, 'teknisi@contoh.test');
        app(UnitNoteService::class)->addNote($unit, 'Unit siap diambil', true, 'teknisi@contoh.test');

        $final = $this->document($client, 'INV-100/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-04', 'Servis laptop', 500000);
        $this->document($client, null, DocumentType::Invoice, DocumentStatus::Draft, '2027-01-05', 'Draft rahasia', 0);
        $this->document($otherClient, 'INV-200/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-05', 'Dokumen klien lain', 0);

        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $admin = $this->admin();
        $response = $this->actingAs($admin)->get('/s/'.$plain);

        $response->assertOk();
        $this->assertPortalHeaders($response);

        $page = $this->inertiaPage($response);
        $this->assertSame('Portal/Show', $page['component']);
        $this->assertSame(['errors', 'portal'], array_keys($page['props']));
        $this->assertArrayNotHasKey('auth', $page['props']);
        $this->assertArrayNotHasKey('nav', $page['props']);
        $this->assertArrayNotHasKey('bot', $page['props']);
        $this->assertSame('unit', $page['props']['portal']['type']);
        $this->assertSame($unit->code, $page['props']['portal']['unit']['code']);
        $this->assertSame(
            UnitStatus::values(),
            array_column($page['props']['portal']['unit']['steps'], 'value'),
        );
        $this->assertSame('diterima', $page['props']['portal']['unit']['status']);
        $this->assertSame('Diterima', $page['props']['portal']['unit']['status_label']);
        $this->assertSame(
            ['bawaan' => ['unit'], 'kurang' => [], 'lebih' => []],
            $page['props']['portal']['unit']['checklist'],
        );
        $this->assertNull($page['props']['portal']['unit']['collected_at']);
        $this->assertSame(
            ['body', 'created_at'],
            array_keys($page['props']['portal']['notes'][0]),
        );
        $this->assertSame('Unit siap diambil', $page['props']['portal']['notes'][0]['body']);
        $this->assertCount(1, $page['props']['portal']['documents']);
        $document = $page['props']['portal']['documents'][0];
        $this->assertSame(
            ['id', 'number', 'type', 'issued_on', 'subject', 'status', 'download_url'],
            array_keys($document),
        );
        $this->assertSame($final->id, $document['id']);
        $this->assertSame(route('portal.document.redirect', ['token' => $plain, 'document' => $final->id]), $document['download_url']);

        $this->assertNoForbiddenKeys($page['props']['portal']);
        $encoded = json_encode($page, JSON_THROW_ON_ERROR);
        foreach ([
            'CATATAN-INTERNAL-RAHASIA',
            'Draft rahasia',
            'Dokumen klien lain',
            'INV-200/VC/I/2027',
            'Klien Portal Rahasia',
            'Klien Lain Portal',
            '500000',
            $token->token_hash,
            'auth',
            'reviewCount',
            'bot',
        ] as $marker) {
            $this->assertStringNotContainsString($marker, $encoded);
        }

        $html = (string) $response->getContent();
        $this->assertStringContainsString('Portal klien - VesaApp', $html);
        $this->assertStringContainsString('bg-background text-text antialiased', $html);
        $this->assertStringNotContainsString('csrf-token', $html);
        $this->assertDoesNotMatchRegularExpression('/<script[^>]+src=["\']https?:/i', $html);
        foreach (['googletagmanager', 'google-analytics', 'facebook', 'hotjar', 'segment'] as $tracker) {
            $this->assertStringNotContainsStringIgnoringCase($tracker, $html);
        }
        $this->assertStringNotContainsString('CATATAN-INTERNAL-RAHASIA', $html);
        $this->assertStringNotContainsString($token->token_hash, $html);
    }

    public function test_token_jadwal_menampilkan_halaman_portal_tanpa_data_internal(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $client = Client::factory()->create(['name' => 'Klien Jadwal Portal']);
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'job_type' => JobType::Cctv->value,
            'starts_at' => Wib::toUtc(Wib::parse('2027-01-06 10:00')),
            'window_end' => Wib::toUtc(Wib::parse('2027-01-06 12:00')),
            'location' => 'Jl. Melati No. 9',
            'problem' => 'MASALAH-INTERNAL-RAHASIA',
            'status' => ScheduleStatus::Terjadwal->value,
        ]);
        $final = $this->document($client, 'SP-100/VC/I/2027', DocumentType::Quote, DocumentStatus::Disetujui, '2027-01-05', 'Pasang CCTV', 900000);

        $issued = app(PortalTokenService::class)->issueForSchedule($schedule, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $response = $this->get('/s/'.$plain);
        $response->assertOk();
        $this->assertPortalHeaders($response);

        $page = $this->inertiaPage($response);
        $this->assertSame('Portal/Show', $page['component']);
        $this->assertSame(['errors', 'portal'], array_keys($page['props']));
        $this->assertSame('schedule', $page['props']['portal']['type']);
        $this->assertSame(
            ['code', 'date', 'starts_at', 'window_end', 'job_type', 'location', 'status'],
            array_keys($page['props']['portal']['schedule']),
        );
        $this->assertSame($schedule->code, $page['props']['portal']['schedule']['code']);
        $this->assertSame('2027-01-06', $page['props']['portal']['schedule']['date']);
        $this->assertSame('cctv', $page['props']['portal']['schedule']['job_type']);
        $this->assertSame('Jl. Melati No. 9', $page['props']['portal']['schedule']['location']);
        $this->assertCount(1, $page['props']['portal']['documents']);
        $this->assertSame($final->id, $page['props']['portal']['documents'][0]['id']);
        $this->assertArrayNotHasKey('notes', $page['props']['portal']);

        $this->assertNoForbiddenKeys($page['props']['portal']);
        $encoded = json_encode($page, JSON_THROW_ON_ERROR);
        foreach (['MASALAH-INTERNAL-RAHASIA', 'Klien Jadwal Portal', '900000', $token->token_hash, 'auth', 'reviewCount'] as $marker) {
            $this->assertStringNotContainsString($marker, $encoded);
        }
    }

    public function test_token_tidak_ada_salah_dicabut_kedaluwarsa_atau_unit_dihapus_404_generik(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $service = app(PortalTokenService::class);

        $issued = $service->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $missing = $this->get('/s/'.str_repeat('A', 43));
        $missing->assertStatus(404);
        $this->assertSame('Tautan tidak berlaku', $missing->getContent());
        $this->assertPortalHeaders($missing);

        $malformed = $this->get('/s/bukan-token');
        $malformed->assertStatus(404);
        $this->assertSame('Tautan tidak berlaku', $malformed->getContent());
        $this->assertPortalHeaders($malformed);

        $service->revoke($token, 'admin@contoh.test');
        $revoked = $this->get('/s/'.$plain);
        $revoked->assertStatus(404);
        $this->assertSame('Tautan tidak berlaku', $revoked->getContent());
        $this->assertPortalHeaders($revoked);

        $expiring = $service->issueForUnit(
            $unit,
            'admin@contoh.test',
            CarbonImmutable::parse('2027-01-05 04:00:00', 'UTC'),
        );
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 04:00:01', 'UTC'));
        $expired = $this->get('/s/'.$expiring['plain_token']);
        $expired->assertStatus(404);
        $this->assertSame('Tautan tidak berlaku', $expired->getContent());
        $this->assertPortalHeaders($expired);

        $toDelete = $service->issueForUnit($unit, 'admin@contoh.test');
        DB::table('units')->where('id', $unit->id)->delete();
        $deleted = $this->get('/s/'.$toDelete['plain_token']);
        $deleted->assertStatus(404);
        $this->assertSame('Tautan tidak berlaku', $deleted->getContent());
    }

    public function test_permintaan_ke_31_dari_ip_dan_token_sama_ditolak_429_dengan_header_portal(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];

        for ($i = 1; $i <= 30; $i++) {
            $response = $this->get('/s/'.$plain);
            $this->assertSame(200, $response->getStatusCode(), "Permintaan ke-{$i} seharusnya berhasil.");
        }

        $limited = $this->get('/s/'.$plain);
        $limited->assertStatus(429);
        $this->assertPortalHeaders($limited);

        $other = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $this->get('/s/'.$other['plain_token'])->assertOk();
    }

    public function test_tidak_ada_route_non_get_di_bawah_s_dan_portal(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $documentId = $this->document($client, 'INV-300/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-05', 'Servis', 100000)->id;

        $requests = [
            ['POST', '/s/'.$plain],
            ['PUT', '/s/'.$plain],
            ['PATCH', '/s/'.$plain],
            ['DELETE', '/s/'.$plain],
            ['POST', '/portal/'.$plain.'/dokumen/'.$documentId],
            ['PUT', '/portal/'.$plain.'/dokumen/'.$documentId],
            ['PATCH', '/portal/'.$plain.'/dokumen/'.$documentId],
            ['DELETE', '/portal/'.$plain.'/dokumen/'.$documentId],
            ['POST', '/portal/berkas/'.$documentId],
            ['PUT', '/portal/berkas/'.$documentId],
            ['PATCH', '/portal/berkas/'.$documentId],
            ['DELETE', '/portal/berkas/'.$documentId],
        ];

        foreach ($requests as [$method, $uri]) {
            $response = $this->call($method, $uri);
            $response->assertStatus(405);
            $this->assertPortalHeaders($response);
        }
    }

    public function test_admin_dapat_menerbitkan_dan_mencabut_tautan_unit_dengan_audit_tanpa_plain_token(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $admin = $this->admin();
        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');

        $issued = $this->actingAs($admin)
            ->postJson("/unit/{$unit->id}/tautan", ['expires_in_days' => 30])
            ->assertStatus(201);

        $payload = $issued->json();
        $this->assertSame(['url', 'link'], array_keys($payload));
        $url = (string) $payload['url'];
        $plain = substr($url, strrpos($url, '/') + 1);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $plain);
        $this->assertSame(route('portal.show', ['token' => $plain]), $url);
        $this->assertSame(
            ['id', 'created_at', 'expires_at', 'last_accessed_at'],
            array_keys($payload['link']),
        );
        $this->assertSame('2027-01-05T03:00:00+00:00', $payload['link']['created_at']);
        $this->assertSame('2027-02-04T03:00:00+00:00', $payload['link']['expires_at']);
        $this->assertNull($payload['link']['last_accessed_at']);
        $this->assertStringNotContainsString($plain, json_encode($payload['link'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('token_hash', $issued->getContent());

        $tokenId = (int) $payload['link']['id'];
        $row = DB::table('access_tokens')->where('id', $tokenId)->first();
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', $plain), $row->token_hash);
        $this->assertStringNotContainsString($plain, json_encode($row, JSON_THROW_ON_ERROR));

        $audit = DB::table('audit_logs')
            ->where('action', 'portal_token_issued')
            ->where('entry_type', 'access_token')
            ->where('entry_id', $tokenId)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $this->assertStringNotContainsString($plain, (string) $audit->changes);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($tokenId, $changes['id']);
        $this->assertSame('unit', $changes['subject_type']);
        $this->assertSame($unit->id, $changes['subject_id']);

        $show = $this->actingAs($admin)->get("/unit/{$unit->id}")->assertOk();
        $show->assertInertia(function ($page) use ($tokenId, $plain) {
            $props = $page->toArray()['props'];
            $this->assertTrue($props['statusLinkAvailable']);
            $this->assertCount(1, $props['portalTokens']);
            $this->assertSame($tokenId, $props['portalTokens'][0]['id']);
            $this->assertSame(
                ['id', 'created_at', 'expires_at', 'last_accessed_at'],
                array_keys($props['portalTokens'][0]),
            );
            $serialized = json_encode($props, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString($plain, $serialized);
            $this->assertStringNotContainsString(hash('sha256', $plain), $serialized);
        });

        $this->get('/s/'.$plain)->assertOk();
        $this->assertNotNull(AccessToken::query()->find($tokenId)?->last_accessed_at);

        $revoked = $this->actingAs($admin)
            ->deleteJson("/tautan-portal/{$tokenId}")
            ->assertOk()
            ->assertJsonPath('revoked', true);

        $revokePayload = $revoked->json();
        $this->assertSame(['revoked', 'link'], array_keys($revokePayload));
        $this->assertSame(
            ['id', 'created_at', 'expires_at', 'last_accessed_at'],
            array_keys($revokePayload['link']),
        );
        $this->assertStringNotContainsString($plain, $revoked->getContent());

        $revokeAudit = DB::table('audit_logs')
            ->where('action', 'portal_token_revoked')
            ->where('entry_type', 'access_token')
            ->where('entry_id', $tokenId)
            ->first();
        $this->assertNotNull($revokeAudit);
        $this->assertSame('admin@contoh.test', $revokeAudit->actor);
        $this->assertStringNotContainsString($plain, (string) $revokeAudit->changes);

        $this->get('/s/'.$plain)->assertStatus(404);

        $this->actingAs($admin)
            ->get("/unit/{$unit->id}")
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame([], $props['portalTokens']);
            });
    }

    public function test_plain_token_tidak_masuk_log_aplikasi_saat_terbit_akses_dan_pencabutan(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Event::fake([MessageLogged::class]);

        $admin = $this->admin();
        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');

        $issued = $this->actingAs($admin)
            ->postJson("/unit/{$unit->id}/tautan", ['expires_in_days' => 30])
            ->assertStatus(201);
        $plain = substr((string) $issued->json('url'), strrpos((string) $issued->json('url'), '/') + 1);
        $tokenId = (int) $issued->json('link.id');

        $this->get('/s/'.$plain)->assertOk();
        $this->actingAs($admin)
            ->deleteJson("/tautan-portal/{$tokenId}")
            ->assertOk();

        Event::assertNotDispatched(MessageLogged::class, function (MessageLogged $event) use ($plain): bool {
            $context = json_encode($event->context, JSON_THROW_ON_ERROR);

            return str_contains((string) $event->message, $plain)
                || str_contains($context, $plain);
        });
    }

    public function test_admin_dapat_menerbitkan_tautan_jadwal_dan_daftar_token_aktif_tampil_di_halaman_jadwal(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $admin = $this->admin();
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2027-01-06 10:00')),
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $issued = $this->actingAs($admin)
            ->postJson("/jadwal/{$schedule->id}/tautan", ['expires_in_days' => 7])
            ->assertStatus(201);
        $payload = $issued->json();
        $plain = substr((string) $payload['url'], strrpos((string) $payload['url'], '/') + 1);
        $tokenId = (int) $payload['link']['id'];
        $this->assertSame('2027-01-12T03:00:00+00:00', $payload['link']['expires_at']);

        $row = DB::table('access_tokens')->where('id', $tokenId)->first();
        $this->assertSame($schedule->id, (int) $row->schedule_id);
        $this->assertNull($row->unit_id);
        $this->assertSame(hash('sha256', $plain), $row->token_hash);

        $this->actingAs($admin)
            ->get('/jadwal?date=2027-01-06')
            ->assertOk()
            ->assertInertia(function ($page) use ($schedule, $tokenId, $plain) {
                $props = $page->toArray()['props'];
                $row = collect($props['schedules'])->firstWhere('id', $schedule->id);
                $this->assertNotNull($row);
                $this->assertCount(1, $row['portal_tokens']);
                $this->assertSame($tokenId, $row['portal_tokens'][0]['id']);
                $this->assertSame(
                    ['id', 'created_at', 'expires_at', 'last_accessed_at'],
                    array_keys($row['portal_tokens'][0]),
                );
                $serialized = json_encode($props, JSON_THROW_ON_ERROR);
                $this->assertStringNotContainsString($plain, $serialized);
                $this->assertStringNotContainsString(hash('sha256', $plain), $serialized);
            });

        $this->actingAs($admin)
            ->deleteJson("/tautan-portal/{$tokenId}")
            ->assertOk();
        $this->get('/s/'.$plain)->assertStatus(404);
    }

    public function test_pengguna_non_admin_dan_validasi_masa_berlaku_ditolak(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));

        $admin = $this->admin();
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);
        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $existing = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');

        $this->actingAs($developer)
            ->postJson("/unit/{$unit->id}/tautan", ['expires_in_days' => 30])
            ->assertStatus(403);
        $this->actingAs($developer)
            ->postJson("/jadwal/{$schedule->id}/tautan", ['expires_in_days' => 30])
            ->assertStatus(403);
        $this->actingAs($developer)
            ->deleteJson("/tautan-portal/{$existing['token']->id}")
            ->assertStatus(403);

        $this->assertSame(1, AccessToken::query()->count());
        $this->assertNull($existing['token']->fresh()->revoked_at);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'portal_token_issued')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'portal_token_revoked')->count());

        foreach ([0, 366, 'abc'] as $invalid) {
            $this->actingAs($admin)
                ->postJson("/unit/{$unit->id}/tautan", ['expires_in_days' => $invalid])
                ->assertStatus(422)
                ->assertJsonValidationErrors('expires_in_days');
        }

        $this->assertSame(1, AccessToken::query()->count());
    }

    private function document(
        Client $client,
        ?string $number,
        DocumentType $type,
        DocumentStatus $status,
        string $issuedOn,
        string $subject,
        int $total,
    ): Document {
        return Document::factory()->create([
            'client_id' => $client->id,
            'type' => $type->value,
            'number' => $number,
            'status' => $status->value,
            'issued_on' => $issuedOn,
            'due_on' => $type === DocumentType::Invoice ? '2027-01-10' : null,
            'subject' => $subject,
            'total' => $total,
            'notes' => 'CATATAN-DOKUMEN-RAHASIA',
        ]);
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }

    private function inertiaPage(TestResponse $response): array
    {
        $page = $response->viewData('page');

        if (is_array($page)) {
            return $page;
        }

        $html = (string) $response->getContent();

        if (preg_match('/data-page="([^"]+)"/', $html, $matches) !== 1) {
            $this->fail('Halaman Inertia portal tidak ditemukan pada respons.');
        }

        $decoded = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertPortalHeaders(TestResponse $response): void
    {
        $headers = $response->headers;
        $csp = (string) $headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $headers->get('X-Frame-Options'));
        $this->assertSame('no-referrer', $headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $headers->get('X-Robots-Tag'));
        $this->assertStringContainsString(
            'camera=()',
            (string) $headers->get('Permissions-Policy'),
        );
        $this->assertStringContainsString(
            'no-store',
            strtolower((string) $headers->get('Cache-Control')),
        );
    }

    private function assertNoForbiddenKeys(array $value, string $path = ''): void
    {
        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $this->assertNotContains(
                    strtolower($key),
                    self::FORBIDDEN_KEYS,
                    "Kunci terlarang '{$key}' ditemukan pada {$path}",
                );
            }

            if (is_array($child)) {
                $childPath = $path === '' ? (string) $key : $path.'.'.$key;
                $this->assertNoForbiddenKeys($child, $childPath);
            }
        }
    }
}
