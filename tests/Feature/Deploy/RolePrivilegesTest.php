<?php

namespace Tests\Feature\Deploy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use PDOException;
use Tests\TestCase;

class RolePrivilegesTest extends TestCase
{
    use RefreshDatabase;

    public function test_vesa_app_cannot_create_tables_but_can_use_regular_tables(): void
    {
        $marker = 'uji-peran-'.bin2hex(random_bytes(6));
        [$migrator, $app] = $this->connections();

        try {
            try {
                $app->exec('CREATE TABLE uji_ddl (id integer)');
                $this->fail('vesa_app seharusnya tidak boleh CREATE TABLE.');
            } catch (PDOException $exception) {
                $this->assertSame('42501', $exception->getCode());
            }

            $insert = $app->prepare('INSERT INTO clients (type, name) VALUES (?, ?)');
            $insert->execute(['perorangan', $marker]);

            $select = $app->prepare('SELECT name FROM clients WHERE name = ?');
            $select->execute([$marker]);
            $this->assertSame($marker, $select->fetchColumn());

            $delete = $app->prepare('DELETE FROM clients WHERE name = ?');
            $delete->execute([$marker]);

            $select->execute([$marker]);
            $this->assertFalse($select->fetchColumn());
        } finally {
            $migrator->prepare('DELETE FROM clients WHERE name = ?')->execute([$marker]);
        }
    }

    public function test_entry_versions_is_append_only_for_vesa_app(): void
    {
        $entryId = random_int(1_000_000, 9_999_999);
        [$migrator, $app] = $this->connections();

        try {
            $insert = $app->prepare(
                "INSERT INTO entry_versions (entry_type, entry_id, version, data, source, created_at) VALUES ('schedule', ?, 1, CAST(? AS jsonb), 'bot', now())"
            );
            $insert->execute([$entryId, '{"status":"terjadwal"}']);

            $select = $app->prepare('SELECT source FROM entry_versions WHERE entry_type = ? AND entry_id = ?');
            $select->execute(['schedule', $entryId]);
            $this->assertSame('bot', $select->fetchColumn());

            foreach ([
                'UPDATE entry_versions SET source = ? WHERE entry_type = ? AND entry_id = ?',
                'DELETE FROM entry_versions WHERE entry_type = ? AND entry_id = ?',
            ] as $index => $sql) {
                try {
                    $statement = $app->prepare($sql);
                    $index === 0
                        ? $statement->execute(['admin', 'schedule', $entryId])
                        : $statement->execute(['schedule', $entryId]);

                    $this->fail('vesa_app seharusnya tidak boleh mengubah/menghapus entry_versions.');
                } catch (PDOException $exception) {
                    $this->assertSame('42501', $exception->getCode());
                }
            }
        } finally {
            $migrator->prepare('DELETE FROM entry_versions WHERE entry_type = ? AND entry_id = ?')
                ->execute(['schedule', $entryId]);
        }
    }

    /**
     * @return array{0: PDO, 1: PDO}
     */
    private function connections(): array
    {
        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'],
            $config['database'],
        );

        $migrator = new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $app = new PDO($dsn, 'vesa_app', 'vesa_app_dev', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        return [$migrator, $app];
    }
}
