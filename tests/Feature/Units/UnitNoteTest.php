<?php

namespace Tests\Feature\Units;

use App\Models\Client;
use App\Models\Unit;
use App\Services\Units\UnitNoteService;
use App\Services\Units\UnitService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDO;
use PDOException;
use Tests\TestCase;

class UnitNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_catatan_internal_dan_klien_tersimpan_berurutan_tanpa_updated_at(): void
    {
        $unit = $this->makeUnit();
        $notes = app(UnitNoteService::class);

        $internal = $notes->addNote($unit, 'Dicek adaptor', false, 'admin@contoh.test');
        $visible = $notes->addNote($unit, 'Unit siap diambil', true, 'Bu Sari');

        $this->assertFalse($internal->fresh()->client_visible);
        $this->assertTrue($visible->fresh()->client_visible);
        $this->assertSame('Dicek adaptor', $internal->fresh()->body);
        $this->assertSame('Bu Sari', $visible->fresh()->author);
        $this->assertNotNull($internal->fresh()->created_at);
        $this->assertTrue(Schema::hasColumn('unit_notes', 'created_at'));
        $this->assertFalse(Schema::hasColumn('unit_notes', 'updated_at'));
        $this->assertSame(2, $unit->notes()->count());

        try {
            $notes->addNote($unit, '', false, 'admin@contoh.test');
            $this->fail('Catatan kosong seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $notes->addNote($unit, str_repeat('a', 2001), false, 'admin@contoh.test');
            $this->fail('Catatan lebih dari 2000 karakter seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_peran_aplikasi_ditolak_update_dan_delete_langsung_catatan_serta_status_log(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert($pdo, "INSERT INTO clients (type, name) VALUES ('perorangan', ?)", ['Klien Uji']);
            $unitId = $this->insert($pdo, <<<'SQL'
                INSERT INTO units (code, client_id, checklist, status)
                VALUES (?, ?, '{"bawaan":["unit","charger"],"kurang":[],"lebih":[]}'::jsonb, 'diterima')
            SQL, ['U-pdo-'.bin2hex(random_bytes(3)), $clientId]);
            $noteId = $this->insert($pdo, <<<'SQL'
                INSERT INTO unit_notes (unit_id, body, client_visible, author)
                VALUES (?, 'Catatan lewat aplikasi', false, 'admin@contoh.test')
            SQL, [$unitId]);
            $logId = $this->insert($pdo, <<<'SQL'
                INSERT INTO unit_status_logs (unit_id, status, actor)
                VALUES (?, 'diterima', 'admin@contoh.test')
            SQL, [$unitId]);

            $this->assertGreaterThan(0, $noteId);
            $this->assertGreaterThan(0, $logId);

            $this->assertRejected($pdo, 'UPDATE unit_notes SET body = ? WHERE id = ?', ['Diubah', $noteId], 'VU001', 'UNIT_NOTE_LOCKED');
            $this->assertRejected($pdo, 'DELETE FROM unit_notes WHERE id = ?', [$noteId], 'VU001', 'UNIT_NOTE_LOCKED');
            $this->assertRejected($pdo, 'UPDATE unit_status_logs SET actor = ? WHERE id = ?', ['Palsu', $logId], 'VU001', 'UNIT_STATUS_LOG_LOCKED');
            $this->assertRejected($pdo, 'DELETE FROM unit_status_logs WHERE id = ?', [$logId], 'VU001', 'UNIT_STATUS_LOG_LOCKED');
            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO unit_note_purge_grants (txid, unit_id)
                VALUES (pg_current_xact_id(), ?)
            SQL, [$unitId], '42501');
            $this->assertRejected($pdo, 'SELECT public.fn_unit_note_has_purge_grant(?)', [$unitId], '42501');
            $this->assertRejected($pdo, 'DELETE FROM unit_note_purge_grants', [], '42501');
        } finally {
            $this->rollback($pdo);
        }
    }

    public function test_trigger_menolak_update_catatan_lewat_eloquent(): void
    {
        $unit = $this->makeUnit();
        $note = app(UnitNoteService::class)->addNote($unit, 'Catatan', false, 'admin@contoh.test');

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('unit_notes')->where('id', $note->id)->update(['body' => 'Diubah']));
    }

    private function makeUnit(): Unit
    {
        $client = Client::factory()->create();

        return app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
    }

    private function appConnection(): PDO
    {
        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'],
            $config['database'],
        );

        $pdo = new PDO($dsn, 'vesa_app', 'vesa_app_dev', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->beginTransaction();

        return $pdo;
    }

    /**
     * @param  list<mixed>  $params
     */
    private function insert(PDO $pdo, string $sql, array $params = []): int
    {
        $statement = $pdo->prepare($sql.' RETURNING id');
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param  list<mixed>  $params
     */
    private function assertRejected(PDO $pdo, string $sql, array $params, string $expectedState, ?string $messageContains = null): void
    {
        $pdo->exec('SAVEPOINT uji_tolak');

        try {
            $statement = $pdo->prepare($sql);
            $statement->execute($params);
            $pdo->exec('RELEASE SAVEPOINT uji_tolak');
            $this->fail("Query seharusnya ditolak: {$sql}");
        } catch (PDOException $exception) {
            $pdo->exec('ROLLBACK TO SAVEPOINT uji_tolak');
            $pdo->exec('RELEASE SAVEPOINT uji_tolak');

            $this->assertSame($expectedState, (string) $exception->getCode(), $exception->getMessage());

            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $exception->getMessage());
            }
        }
    }

    private function rollback(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
