<?php

namespace Tests\Feature\Schedules;

use App\Models\Client;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConcurrentScheduleWriterTest extends TestCase
{
    use DatabaseMigrations;

    public function test_hundred_parallel_saves_produce_hundred_unique_codes(): void
    {
        $client = Client::query()->create([
            'type' => 'perorangan',
            'name' => 'Bu Contoh',
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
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

        $script = base_path('tests/Support/schedule-writer-child.php');
        $startAt = microtime(true) + 1.0;
        $processes = [];

        for ($index = 0; $index < 100; $index++) {
            $payload = json_encode([
                'env' => $env,
                'start_at' => $startAt,
                'draft' => [
                    'jenis' => 'jadwal',
                    'client_id' => $client->id,
                    'contact_id' => null,
                    'job_type' => 'laptop_komputer',
                    'starts_at' => '2026-12-23 08:22:00',
                    'window_end' => null,
                    'duration_min' => 60,
                    'time_exact' => true,
                    'tentative' => false,
                    'location' => null,
                    'problem' => 'Servis paralel '.$index,
                    'status' => 'terjadwal',
                ],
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

        $codes = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $this->assertSame(0, $exitCode, "Child gagal: {$stderr}");
            $codes[] = trim($stdout);
        }

        $this->assertCount(100, $codes);
        $this->assertCount(100, array_unique($codes));
        $this->assertSame(100, DB::table('schedules')->count());
        $this->assertSame(100, DB::table('entry_versions')->where('entry_type', 'schedule')->count());
        $this->assertSame(100, DB::table('audit_logs')->where('entry_type', 'schedule')->count());

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^J-\d+$/', $code);
        }
    }
}
