<?php

namespace Tests\Feature\Portal;

use App\Models\AccessToken;
use App\Models\Client;
use App\Models\Schedule;
use App\Models\Unit;
use App\Services\Portal\PortalTokenService;
use App\Services\Units\UnitService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PDOException;
use Tests\TestCase;

class PortalTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_menerbitkan_token_unit_menyimpan_hash_kuat_dan_audit_tanpa_plain(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'));
        $unit = $this->makeUnit();
        $service = app(PortalTokenService::class);

        $issued = $service->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $plain);
        $decoded = base64_decode(strtr($plain, '-_', '+/').'=', true);
        $this->assertIsString($decoded);
        $this->assertSame(32, strlen($decoded));
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertSame($unit->id, $token->unit_id);
        $this->assertNull($token->schedule_id);
        $this->assertSame('2027-01-31 03:00:00', $token->expires_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 03:00:00', $token->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($token->revoked_at);
        $this->assertNull($token->last_accessed_at);
        $this->assertTrue($token->isActive());

        $row = DB::table('access_tokens')->where('id', $token->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', $plain), $row->token_hash);
        $this->assertStringNotContainsString($plain, json_encode($row, JSON_THROW_ON_ERROR));

        $audit = DB::table('audit_logs')
            ->where('action', 'portal_token_issued')
            ->where('entry_id', $token->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('access_token', $audit->entry_type);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($token->id, $changes['id']);
        $this->assertSame('unit', $changes['subject_type']);
        $this->assertSame($unit->id, $changes['subject_id']);
        $this->assertSame('2027-01-31T03:00:00+00:00', $changes['expires_at']);
        $this->assertStringNotContainsString($plain, (string) $audit->changes);

        $second = $service->issueForUnit($unit, 'admin@contoh.test');
        $this->assertNotSame($plain, $second['plain_token']);
        $this->assertNotSame($token->token_hash, $second['token']->token_hash);
        $this->assertSame(2, AccessToken::query()->where('unit_id', $unit->id)->count());
    }

    public function test_issue_schedule_dan_batas_masa_berlaku(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'));
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $service = app(PortalTokenService::class);

        $expires = CarbonImmutable::parse('2027-01-08 10:00:00', 'Asia/Jakarta');
        $issued = $service->issueForSchedule($schedule, 'admin@contoh.test', $expires);

        $this->assertNull($issued['token']->unit_id);
        $this->assertSame($schedule->id, $issued['token']->schedule_id);
        $this->assertSame('2027-01-08 03:00:00', $issued['token']->expires_at->utc()->format('Y-m-d H:i:s'));

        $audit = DB::table('audit_logs')
            ->where('action', 'portal_token_issued')
            ->where('entry_id', $issued['token']->id)
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('schedule', $changes['subject_type']);
        $this->assertSame($schedule->id, $changes['subject_id']);
        $this->assertStringNotContainsString($issued['plain_token'], (string) $audit->changes);

        $max = $service->issueForSchedule(
            $schedule,
            'admin@contoh.test',
            CarbonImmutable::parse('2028-01-01 03:00:00', 'UTC'),
        );
        $this->assertSame('2028-01-01 03:00:00', $max['token']->expires_at->utc()->format('Y-m-d H:i:s'));

        foreach ([
            CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'),
            CarbonImmutable::parse('2027-01-01 02:59:59', 'UTC'),
            CarbonImmutable::parse('2028-01-01 03:00:01', 'UTC'),
        ] as $invalid) {
            try {
                $service->issueForSchedule($schedule, 'admin@contoh.test', $invalid);
                $this->fail('Masa berlaku tidak sah seharusnya ditolak.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(2, AccessToken::query()->where('schedule_id', $schedule->id)->count());
    }

    public function test_resolve_menolak_token_salah_dicabut_dan_kedaluwarsa_serta_memperbarui_last_accessed_at(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'));
        $unit = $this->makeUnit();
        $service = app(PortalTokenService::class);
        $issued = $service->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $this->assertNull($service->resolve('token-salah'));
        $this->assertNull($service->resolve(str_repeat('A', 43)));

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:05:00', 'UTC'));
        $resolved = $service->resolve($plain);
        $this->assertNotNull($resolved);
        $this->assertSame($token->id, $resolved->id);
        $this->assertSame('2027-01-01 03:05:00', $resolved->last_accessed_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 03:05:00', $token->fresh()->last_accessed_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(
            1,
            DB::table('audit_logs')->where('entry_type', 'access_token')->where('entry_id', $token->id)->count(),
        );

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:10:00', 'UTC'));
        $revoked = $service->revoke($token, 'admin@contoh.test');
        $this->assertSame('2027-01-01 03:10:00', $revoked->revoked_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($service->resolve($plain));
        $this->assertFalse($revoked->isActive());

        $audit = DB::table('audit_logs')
            ->where('action', 'portal_token_revoked')
            ->where('entry_id', $token->id)
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($token->id, $changes['id']);
        $this->assertSame('unit', $changes['subject_type']);
        $this->assertSame($unit->id, $changes['subject_id']);
        $this->assertSame('2027-01-31T03:00:00+00:00', $changes['expires_at']);
        $this->assertSame('2027-01-01T03:10:00+00:00', $changes['revoked_at']);
        $this->assertStringNotContainsString($plain, (string) $audit->changes);

        $service->revoke($token, 'admin@contoh.test');
        $this->assertSame(
            1,
            DB::table('audit_logs')->where('action', 'portal_token_revoked')->where('entry_id', $token->id)->count(),
        );

        $expiredIssue = $service->issueForUnit(
            $unit,
            'admin@contoh.test',
            CarbonImmutable::parse('2027-01-01 04:00:00', 'UTC'),
        );
        $this->assertNotNull($service->resolve($expiredIssue['plain_token']));

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 04:00:00', 'UTC'));
        $this->assertNull($service->resolve($expiredIssue['plain_token']));
    }

    public function test_token_unit_terhapus_saat_unit_dihapus_dan_tidak_dapat_diresolve(): void
    {
        $unit = $this->makeUnit();
        $service = app(PortalTokenService::class);
        $issued = $service->issueForUnit($unit, 'admin@contoh.test');

        DB::table('units')->where('id', $unit->id)->delete();

        $this->assertNull(AccessToken::query()->find($issued['token']->id));
        $this->assertNull($service->resolve($issued['plain_token']));
    }

    public function test_active_for_hanya_mengembalikan_token_aktif_subjek_terkait(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'));
        $client = Client::factory()->create();
        $unit = $this->makeUnit($client);
        $otherUnit = $this->makeUnit($client);
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $service = app(PortalTokenService::class);

        $unitActive = $service->issueForUnit($unit, 'admin@contoh.test')['token'];
        $unitRevoked = $service->issueForUnit($unit, 'admin@contoh.test')['token'];
        $service->revoke($unitRevoked, 'admin@contoh.test');
        $unitExpired = $service->issueForUnit(
            $unit,
            'admin@contoh.test',
            CarbonImmutable::parse('2027-01-01 04:00:00', 'UTC'),
        )['token'];
        $otherActive = $service->issueForUnit($otherUnit, 'admin@contoh.test')['token'];
        $scheduleActive = $service->issueForSchedule($schedule, 'admin@contoh.test')['token'];

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 05:00:00', 'UTC'));

        $activeIds = $service->activeFor($unit)->pluck('id')->all();
        $this->assertSame([$unitActive->id], $activeIds);
        $this->assertSame([$scheduleActive->id], $service->activeFor($schedule)->pluck('id')->all());
        $this->assertNotContains($unitRevoked->id, $activeIds);
        $this->assertNotContains($unitExpired->id, $activeIds);
        $this->assertNotContains($otherActive->id, $activeIds);
    }

    public function test_skema_menolak_token_tanpa_subjek_dua_subjek_dan_hash_ganda(): void
    {
        $client = Client::factory()->create();
        $unit = $this->makeUnit($client);
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $expires = '2027-01-31 03:00:00+00';

        $this->assertQueryFails(fn () => $this->rawInsertToken(hash('sha256', 'tanpa-subjek'), null, null, $expires));
        $this->assertQueryFails(fn () => $this->rawInsertToken(hash('sha256', 'dua-subjek'), $unit->id, $schedule->id, $expires));

        $duplicate = hash('sha256', 'hash-ganda');
        $this->rawInsertToken($duplicate, $unit->id, null, $expires);
        $this->assertQueryFails(fn () => $this->rawInsertToken($duplicate, $unit->id, null, $expires));
    }

    public function test_peran_vesa_app_dapat_mengelola_access_tokens_dan_ddl_ditolak(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert(
                $pdo,
                "INSERT INTO clients (type, name) VALUES ('perorangan', ?)",
                ['Klien Peran Aplikasi'],
            );
            $unitId = $this->insert($pdo, <<<'SQL'
                INSERT INTO units (code, client_id, checklist, status)
                VALUES (?, ?, '{"bawaan":["unit"],"kurang":[],"lebih":[]}'::jsonb, 'diterima')
            SQL, ['U-app-'.bin2hex(random_bytes(3)), $clientId]);
            $scheduleId = $this->insert($pdo, <<<'SQL'
                INSERT INTO schedules (code, client_id, job_type, starts_at, status)
                VALUES (?, ?, 'lainnya', CAST(? AS timestamptz), 'terjadwal')
            SQL, ['J-app-'.bin2hex(random_bytes(3)), $clientId, '2027-01-01 04:00:00+00']);

            $hash = hash('sha256', 'token-app');
            $tokenId = $this->insert($pdo, <<<'SQL'
                INSERT INTO access_tokens (token_hash, unit_id, expires_at)
                VALUES (?, ?, CAST(? AS timestamptz))
            SQL, [$hash, $unitId, '2027-01-31 03:00:00+00']);

            $statement = $pdo->prepare('SELECT token_hash, last_accessed_at, revoked_at FROM access_tokens WHERE id = ?');
            $statement->execute([$tokenId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($hash, $row['token_hash']);
            $this->assertNull($row['last_accessed_at']);
            $this->assertNull($row['revoked_at']);

            $update = $pdo->prepare(
                'UPDATE access_tokens SET last_accessed_at = CAST(? AS timestamptz), revoked_at = CAST(? AS timestamptz) WHERE id = ?',
            );
            $update->execute(['2027-01-01 03:05:00+00', '2027-01-01 03:10:00+00', $tokenId]);
            $this->assertSame(1, $update->rowCount());

            $this->assertRejected($pdo, 'ALTER TABLE access_tokens ADD COLUMN uji integer', [], '42501');
            $this->assertRejected($pdo, 'CREATE TABLE access_tokens_uji (id integer)', [], '42501');
            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO access_tokens (token_hash, unit_id, schedule_id, expires_at)
                VALUES (?, ?, ?, CAST(? AS timestamptz))
            SQL, [hash('sha256', 'dua-subjek-app'), $unitId, $scheduleId, '2027-01-31 03:00:00+00'], '23514');
            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO access_tokens (token_hash, unit_id, expires_at)
                VALUES (?, ?, CAST(? AS timestamptz))
            SQL, [$hash, $unitId, '2027-01-31 03:00:00+00'], '23505');

            $delete = $pdo->prepare('DELETE FROM units WHERE id = ?');
            $delete->execute([$unitId]);
            $check = $pdo->prepare('SELECT COUNT(*) FROM access_tokens WHERE id = ?');
            $check->execute([$tokenId]);
            $this->assertSame('0', (string) $check->fetchColumn());
        } finally {
            $this->rollback($pdo);
        }
    }

    private function makeUnit(?Client $client = null): Unit
    {
        $client ??= Client::factory()->create();

        return app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
    }

    private function rawInsertToken(string $hash, ?int $unitId, ?int $scheduleId, string $expiresAt): void
    {
        DB::table('access_tokens')->insert([
            'token_hash' => $hash,
            'unit_id' => $unitId,
            'schedule_id' => $scheduleId,
            'expires_at' => $expiresAt,
        ]);
    }

    private function assertQueryFails(callable $callback): void
    {
        try {
            DB::transaction(static function () use ($callback): void {
                $callback();
            });
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Query seharusnya ditolak oleh constraint PostgreSQL.');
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
    private function assertRejected(PDO $pdo, string $sql, array $params, string $expectedState): void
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
        }
    }

    private function rollback(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
