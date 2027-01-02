<?php

namespace Tests\Feature\Portal;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Enums\UnitStatus;
use App\Models\Client;
use App\Models\Document;
use App\Models\Schedule;
use App\Services\Portal\PortalDataBuilder;
use App\Services\Portal\PortalTokenService;
use App\Services\Units\UnitNoteService;
use App\Services\Units\UnitService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PortalDataBuilderTest extends TestCase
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

    public function test_token_unit_hanya_mengembalikan_data_unit_catatan_visible_dan_dokumen_final_klien_termasuk_merge(): void
    {
        $clientA = Client::factory()->create(['name' => 'Klien Utama Rahasia']);
        $clientC = Client::factory()->create(['name' => 'Klien Duplikat C', 'merged_into_id' => $clientA->id]);
        $clientD = Client::factory()->create(['name' => 'Klien Duplikat D', 'merged_into_id' => $clientC->id]);
        $clientB = Client::factory()->create(['name' => 'Klien Lain Rahasia']);

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 02:00:00', 'UTC'));
        $unitService = app(UnitService::class);
        $unit = $unitService->create(['client_id' => $clientA->id], 'admin@contoh.test', 'admin');
        $unit = $unitService->addChecklistItem($unit, 'kurang', 'tas', 1, 'admin@contoh.test', 'admin');
        $unit = $unitService->transition($unit, UnitStatus::Diagnosa, 2, 'admin@contoh.test', 'admin');
        $unit = $unitService->transition($unit, UnitStatus::MenungguPersetujuan, 3, 'admin@contoh.test', 'admin');
        $unit = $unitService->transition($unit, UnitStatus::Dikerjakan, 4, 'admin@contoh.test', 'admin');
        $unit = $unitService->transition($unit, UnitStatus::Selesai, 5, 'admin@contoh.test', 'admin');

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 10:00:00', 'UTC'));
        $unit = $unitService->transition($unit, UnitStatus::Diambil, 6, 'admin@contoh.test', 'admin');

        $noteService = app(UnitNoteService::class);
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'));
        $noteService->addNote($unit, 'Unit sudah diterima', true, 'teknisi@contoh.test');
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 04:00:00', 'UTC'));
        $noteService->addNote($unit, 'CATATAN-INTERNAL-RAHASIA', false, 'teknisi@contoh.test');
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 05:00:00', 'UTC'));
        $noteService->addNote($unit, 'Sedang dikerjakan', true, 'teknisi@contoh.test');

        $docA = $this->document($clientA, 'INV-001/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-02', 'Servis laptop', 500000);
        $docC = $this->document($clientC, 'SP-001/VC/I/2027', DocumentType::Quote, DocumentStatus::Disetujui, '2027-01-03', 'Pasang CCTV', 750000);
        $docD = $this->document($clientD, 'KW-001/VC/I/2027', DocumentType::Receipt, DocumentStatus::Terbit, '2027-01-04', 'Pembayaran', 300000);

        $this->document($clientA, null, DocumentType::Invoice, DocumentStatus::Draft, '2027-01-05', 'Draft rahasia');
        $this->document($clientA, 'INV-002/VC/I/2027', DocumentType::Invoice, DocumentStatus::Dibatalkan, '2027-01-05', 'Batal');
        $this->document($clientA, 'SP-002/VC/I/2027', DocumentType::Quote, DocumentStatus::Ditolak, '2027-01-05', 'Ditolak');
        $this->document($clientA, 'SP-003/VC/I/2027', DocumentType::Quote, DocumentStatus::Kedaluwarsa, '2027-01-05', 'Kedaluwarsa');
        $this->document($clientB, 'INV-003/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-06', 'Dokumen Klien Lain');

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 11:00:00', 'UTC'));
        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $data = app(PortalDataBuilder::class)->forToken($issued['token']);

        $this->assertSame(['type', 'unit', 'notes', 'documents'], array_keys($data));
        $this->assertSame('unit', $data['type']);
        $this->assertSame($unit->code, $data['unit']['code']);
        $this->assertSame('diambil', $data['unit']['status']);
        $this->assertSame('Diambil', $data['unit']['status_label']);
        $this->assertSame(UnitStatus::values(), array_column($data['unit']['steps'], 'value'));
        $this->assertSame(
            ['bawaan' => ['unit'], 'kurang' => ['tas'], 'lebih' => []],
            $data['unit']['checklist'],
        );
        $this->assertSame('2027-01-01T17:00:00+07:00', $data['unit']['collected_at']);

        $this->assertCount(2, $data['notes']);
        $this->assertSame(['Unit sudah diterima', 'Sedang dikerjakan'], array_column($data['notes'], 'body'));
        $this->assertSame(
            ['2027-01-01T10:00:00+07:00', '2027-01-01T12:00:00+07:00'],
            array_column($data['notes'], 'created_at'),
        );

        $this->assertSame(
            ['KW-001/VC/I/2027', 'SP-001/VC/I/2027', 'INV-001/VC/I/2027'],
            array_column($data['documents'], 'number'),
        );
        $this->assertSame(
            [$docD->id, $docC->id, $docA->id],
            array_column($data['documents'], 'id'),
        );
        foreach ($data['documents'] as $document) {
            $this->assertSame(['id', 'number', 'type', 'issued_on', 'subject', 'status'], array_keys($document));
        }

        $this->assertNoForbiddenKeys($data);
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        foreach ([
            'CATATAN-INTERNAL-RAHASIA',
            'CATATAN-DOKUMEN-RAHASIA',
            'Dokumen Klien Lain',
            'INV-003/VC/I/2027',
            'Klien Utama Rahasia',
            'Klien Lain Rahasia',
            '500000',
            '750000',
            '300000',
            $issued['plain_token'],
            $issued['token']->token_hash,
        ] as $marker) {
            $this->assertStringNotContainsString($marker, $encoded);
        }
    }

    public function test_token_jadwal_hanya_mengembalikan_info_jadwal_dan_dokumen_klien(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-02 01:00:00', 'UTC'));
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $client = Client::factory()->create(['name' => 'Klien Jadwal Rahasia']);
        $other = Client::factory()->create(['name' => 'Klien Lain Jadwal']);
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'job_type' => JobType::Cctv->value,
            'starts_at' => '2027-01-02 03:30:00+00',
            'window_end' => '2027-01-02 05:00:00+00',
            'location' => 'Jl. Contoh No. 2',
            'problem' => 'MASALAH-INTERNAL-RAHASIA',
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $final = $this->document($client, 'INV-010/VC/I/2027', DocumentType::Invoice, DocumentStatus::Lunas, '2027-01-02', 'Servis CCTV', 900000);
        $this->document($client, null, DocumentType::Invoice, DocumentStatus::Draft, '2027-01-03', 'Draft jadwal');
        $this->document($client, 'SP-010/VC/I/2027', DocumentType::Quote, DocumentStatus::Ditolak, '2027-01-03', 'Ditolak');
        $this->document($other, 'INV-011/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-03', 'Dokumen Klien Lain');

        $issued = app(PortalTokenService::class)->issueForSchedule($schedule, 'admin@contoh.test');
        $data = app(PortalDataBuilder::class)->forToken($issued['token']);

        $this->assertSame(['type', 'schedule', 'documents'], array_keys($data));
        $this->assertSame('schedule', $data['type']);
        $this->assertSame(
            ['code', 'date', 'starts_at', 'window_end', 'job_type', 'location', 'status'],
            array_keys($data['schedule']),
        );
        $this->assertMatchesRegularExpression('/^J-\d+$/', $data['schedule']['code']);
        $this->assertSame('2027-01-02', $data['schedule']['date']);
        $this->assertSame('2027-01-02T10:30:00+07:00', $data['schedule']['starts_at']);
        $this->assertSame('2027-01-02T12:00:00+07:00', $data['schedule']['window_end']);
        $this->assertSame('cctv', $data['schedule']['job_type']);
        $this->assertSame('Jl. Contoh No. 2', $data['schedule']['location']);
        $this->assertSame('terjadwal', $data['schedule']['status']);

        $this->assertCount(1, $data['documents']);
        $this->assertSame($final->id, $data['documents'][0]['id']);
        $this->assertSame('INV-010/VC/I/2027', $data['documents'][0]['number']);
        $this->assertSame('Lunas', $data['documents'][0]['status']);

        $this->assertNoForbiddenKeys($data);
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        foreach ([
            'MASALAH-INTERNAL-RAHASIA',
            'Dokumen Klien Lain',
            'INV-011/VC/I/2027',
            'Klien Jadwal Rahasia',
            '900000',
            $issued['plain_token'],
            $issued['token']->token_hash,
        ] as $marker) {
            $this->assertStringNotContainsString($marker, $encoded);
        }
    }

    public function test_klien_subjek_ter_merge_ke_klien_lain_tetap_menampilkan_dokumen_rantai(): void
    {
        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $oldDoc = $this->document($client, 'INV-020/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-02', 'Dokumen Lama');

        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');

        $root = Client::factory()->create();
        $client->forceFill(['merged_into_id' => $root->id, 'archived_at' => now('UTC')])->save();
        $rootDoc = $this->document($root, 'INV-021/VC/I/2027', DocumentType::Invoice, DocumentStatus::Lunas, '2027-01-03', 'Dokumen Utama');

        $data = app(PortalDataBuilder::class)->forToken($issued['token']);

        $this->assertSame(
            [$rootDoc->id, $oldDoc->id],
            array_column($data['documents'], 'id'),
        );
        $this->assertNoForbiddenKeys($data);
    }

    public function test_token_jadwal_menampilkan_dokumen_klien_ter_merge(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-02 01:00:00', 'UTC'));
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $oldDoc = $this->document($client, 'INV-030/VC/I/2027', DocumentType::Invoice, DocumentStatus::Terkirim, '2027-01-02', 'Dokumen Lama');

        $issued = app(PortalTokenService::class)->issueForSchedule($schedule, 'admin@contoh.test');

        $root = Client::factory()->create();
        $client->forceFill(['merged_into_id' => $root->id, 'archived_at' => now('UTC')])->save();
        $rootDoc = $this->document($root, 'INV-031/VC/I/2027', DocumentType::Invoice, DocumentStatus::Lunas, '2027-01-03', 'Dokumen Utama');

        $data = app(PortalDataBuilder::class)->forToken($issued['token']);

        $this->assertSame(
            [$rootDoc->id, $oldDoc->id],
            array_column($data['documents'], 'id'),
        );
        $this->assertNoForbiddenKeys($data);
    }

    private function document(
        Client $client,
        ?string $number,
        DocumentType $type,
        DocumentStatus $status,
        string $issuedOn,
        string $subject,
        int $total = 0,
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
