<?php

namespace Tests\Feature\Audit;

use App\Models\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConcurrentEntryWriterTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_concurrent_updates_with_same_expected_version_yield_one_winner(): void
    {
        $schedule = Schedule::factory()->create([
            'problem' => 'Awal',
            'status' => 'terjadwal',
        ]);

        $db = config('database.connections.pgsql');
        $env = [
            'APP_ENV' => 'testing',
            'APP_KEY' => config('app.key'),
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'],
            'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) ($db['password'] ?? ''),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'),
        ];

        $script = base_path('tests/Support/entry-writer-child.php');
        $startAt = microtime(true) + 0.5;

        $processes = [];

        foreach (['Pertama', 'Kedua'] as $index => $problem) {
            $payload = json_encode([
                'env' => $env,
                'start_at' => $startAt,
                'id' => $schedule->id,
                'expected_version' => 1,
                'changes' => ['problem' => $problem],
                'actor' => "tester{$index}",
            ], JSON_THROW_ON_ERROR);

            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $script, $payload],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                base_path(),
                null,
                ['bypass_shell' => true],
            );

            $this->assertIsResource($process);
            fclose($pipes[0]);

            $processes[] = [$process, $pipes];
        }

        $results = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame(0, $exitCode, "Child gagal: {$stderr}");
            $results[] = trim($stdout);
        }

        sort($results);

        $this->assertSame(['MISMATCH:2', 'OK'], $results);

        $fresh = $schedule->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertContains($fresh->problem, ['Pertama', 'Kedua']);

        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
    }
}
