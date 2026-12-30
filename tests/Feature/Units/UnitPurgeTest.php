<?php

namespace Tests\Feature\Units;

use App\Models\Client;
use App\Models\Unit;
use App\Models\UnitStatusLog;
use App\Services\Units\UnitNoteService;
use App\Services\Units\UnitService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class UnitPurgeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_purge_menghapus_catatan_unit_diambil_8_hari_mempertahankan_6_hari_dan_audit_tanpa_isi(): void
    {
        Carbon::setTestNow('2026-12-30 10:00:00');
        $client = Client::factory()->create();
        $units = app(UnitService::class);
        $notes = app(UnitNoteService::class);

        $old = $units->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $fresh = $units->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $boundary = $units->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');

        DB::table('units')->where('id', $old->id)->update([
            'status' => 'diambil',
            'collected_at' => now('UTC')->subDays(8),
        ]);
        DB::table('units')->where('id', $fresh->id)->update([
            'status' => 'diambil',
            'collected_at' => now('UTC')->subDays(6),
        ]);
        DB::table('units')->where('id', $boundary->id)->update([
            'status' => 'diambil',
            'collected_at' => now('UTC')->subDays(7),
        ]);

        $notes->addNote($old, 'Catatan internal lama', false, 'admin@contoh.test');
        $notes->addNote($old, 'Catatan klien lama', true, 'admin@contoh.test');
        $notes->addNote($fresh, 'Catatan masih baru', false, 'admin@contoh.test');
        $notes->addNote($boundary, 'Catatan tepat tujuh hari', true, 'admin@contoh.test');

        foreach ([$old, $fresh, $boundary] as $unit) {
            UnitStatusLog::query()->create([
                'unit_id' => $unit->id,
                'status' => 'diambil',
                'approved_amount' => null,
                'channel' => null,
                'actor' => 'admin@contoh.test',
                'created_at' => now('UTC'),
            ]);
        }

        $this->artisan('units:purge-notes')->assertSuccessful();

        $this->assertSame(0, DB::table('unit_notes')->where('unit_id', $old->id)->count());
        $this->assertSame(1, DB::table('unit_notes')->where('unit_id', $fresh->id)->count());
        $this->assertSame(0, DB::table('unit_notes')->where('unit_id', $boundary->id)->count());
        $this->assertSame(3, Unit::query()->count());
        $this->assertSame(3, UnitStatusLog::query()->count());

        $oldAudit = DB::table('audit_logs')
            ->where('action', 'unit_notes_purged')
            ->where('entry_type', 'unit')
            ->where('entry_id', $old->id)
            ->first();
        $this->assertNotNull($oldAudit);
        $changes = json_decode((string) $oldAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $changes['count']);
        $this->assertStringNotContainsString('Catatan internal lama', (string) $oldAudit->changes);
        $this->assertStringNotContainsString('Catatan klien lama', (string) $oldAudit->changes);

        $boundaryAudit = DB::table('audit_logs')
            ->where('action', 'unit_notes_purged')
            ->where('entry_id', $boundary->id)
            ->first();
        $this->assertNotNull($boundaryAudit);
        $this->assertSame(1, json_decode((string) $boundaryAudit->changes, true, 512, JSON_THROW_ON_ERROR)['count']);
        $this->assertNull(DB::table('audit_logs')->where('action', 'unit_notes_purged')->where('entry_id', $fresh->id)->first());
    }

    public function test_perintah_terjadwal_harian_wib_terdaftar(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('units:purge-notes')
            ->assertSuccessful();
    }

    public function test_peran_aplikasi_dapat_menjalankan_purge_lewat_fungsi(): void
    {
        Carbon::setTestNow('2026-12-30 10:00:00');

        $config = config('database.connections.pgsql');
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);
        $pdo = new PDO($dsn, 'vesa_app', 'vesa_app_dev', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->beginTransaction();

        try {
            $clientStatement = $pdo->prepare("INSERT INTO clients (type, name) VALUES ('perorangan', ?) RETURNING id");
            $clientStatement->execute(['Klien Purge']);
            $clientId = (int) $clientStatement->fetchColumn();

            $unitStatement = $pdo->prepare(<<<'SQL'
                INSERT INTO units (code, client_id, checklist, status, collected_at)
                VALUES (?, ?, '{"bawaan":["unit","charger"],"kurang":[],"lebih":[]}'::jsonb, 'diambil', CAST(? AS timestamptz))
                RETURNING id
            SQL);
            $unitStatement->execute([
                'U-pdo-'.bin2hex(random_bytes(3)),
                $clientId,
                now('UTC')->subDays(8)->format('Y-m-d H:i:s.uP'),
            ]);
            $unitId = (int) $unitStatement->fetchColumn();

            $noteStatement = $pdo->prepare('INSERT INTO unit_notes (unit_id, body, client_visible, author) VALUES (?, ?, false, ?)');
            $noteStatement->execute([$unitId, 'Akan dihapus', 'admin@contoh.test']);

            $statement = $pdo->prepare('SELECT unit_id, purged_count FROM public.fn_purge_unit_notes(CAST(? AS timestamptz))');
            $statement->execute([now('UTC')->format('Y-m-d H:i:s.uP')]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

            $this->assertCount(1, $rows);
            $this->assertSame($unitId, (int) $rows[0]['unit_id']);
            $this->assertSame(1, (int) $rows[0]['purged_count']);

            $check = $pdo->prepare('SELECT COUNT(*) FROM unit_notes WHERE unit_id = ?');
            $check->execute([$unitId]);
            $this->assertSame('0', (string) $check->fetchColumn());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
