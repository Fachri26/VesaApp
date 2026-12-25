<?php

namespace Tests\Feature\Telegram;

use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConcurrentIntakeTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_concurrent_requests_with_same_update_id_store_one_row_and_dispatch_once(): void
    {
        TelegramUser::create([
            'telegram_id' => 1001,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);

        $update = [
            'update_id' => 900100,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 1001, 'first_name' => 'Budi'],
                'chat' => ['id' => 1001, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => 'Pesan paralel',
            ],
        ];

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
            'QUEUE_CONNECTION' => 'database',
            'PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'),
        ];

        $script = base_path('tests/Support/intake-child.php');
        $startAt = microtime(true) + 0.5;

        $processes = [];

        foreach ([1, 2] as $index) {
            $payload = json_encode([
                'env' => $env,
                'start_at' => $startAt,
                'update' => $update,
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

        $inserted = array_values(array_filter($results, fn (string $result) => str_starts_with($result, 'INSERTED:')));
        $skipped = array_values(array_filter($results, fn (string $result) => $result === 'SKIP'));

        $this->assertCount(1, $inserted, 'Hasil child: '.implode(', ', $results));
        $this->assertCount(1, $skipped, 'Hasil child: '.implode(', ', $results));

        $this->assertSame(1, DB::table('pesan_masuk')->where('update_id', 900100)->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }
}
