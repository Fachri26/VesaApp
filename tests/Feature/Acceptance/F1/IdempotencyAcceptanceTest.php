<?php

namespace Tests\Feature\Acceptance\F1;

use App\Jobs\ProcessIncomingMessage;
use App\Models\Client;
use App\Models\TelegramUser;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Schedules\ScheduleWriter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('acceptance-f1')]
class IdempotencyAcceptanceTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'secret-webhook-uji-bukan-rahasia';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.webhook_secret_previous' => null,
            'telegram.mode' => 'webhook',
        ]);
    }

    public function test_duplicate_webhook_update_stores_one_row_and_dispatches_one_job(): void
    {
        Queue::fake();
        $this->registerUser(1001);

        $update = $this->textUpdate(960001, 1001, 'Rabu, abis ashar saya ke rumah Bu Contoh');
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $update, $headers)->assertOk()->assertExactJson(['ok' => true]);
        $this->postJson('/telegram/webhook', $update, $headers)->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 1);
        $message = DB::table('pesan_masuk')->first();
        $this->assertSame(960001, (int) $message->update_id);

        Queue::assertPushed(ProcessIncomingMessage::class, 1);
        Queue::assertPushed(ProcessIncomingMessage::class, fn (ProcessIncomingMessage $job) => $job->messageId === (int) $message->id);
    }

    public function test_concurrent_duplicate_update_stores_one_row(): void
    {
        TelegramUser::create([
            'telegram_id' => 1001,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);

        $update = [
            'update_id' => 960100,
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
        $this->assertSame(1, DB::table('pesan_masuk')->where('update_id', 960100)->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_same_parse_result_id_saves_only_one_schedule(): void
    {
        $client = Client::query()->create([
            'type' => 'perorangan',
            'name' => 'Bu Contoh',
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);

        $messageId = DB::table('pesan_masuk')->insertGetId([
            'update_id' => 960200,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 1,
            'status' => 'selesai',
            'attempts' => 0,
            'available_at' => now(),
            'received_at' => now(),
        ]);
        $parseResultId = (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now(),
        ]);

        $draft = EntryDraft::fromArray([
            'jenis' => 'jadwal',
            'client_id' => $client->id,
            'contact_id' => null,
            'job_type' => 'laptop_komputer',
            'starts_at' => '2026-12-23 08:51:00',
            'window_end' => null,
            'duration_min' => 60,
            'time_exact' => true,
            'tentative' => false,
            'location' => null,
            'problem' => 'Servis laptop',
            'status' => 'terjadwal',
            'tanggal_lengkap_wib' => 'Rabu, 23 Desember 2026',
        ]);

        $writer = app(ScheduleWriter::class);
        $first = $writer->createFromBot($draft, 'terjadwal', 'bot', $parseResultId, '1001');
        $second = $writer->createFromBot($draft, 'terjadwal', 'bot', $parseResultId, '1001');

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->count());
    }

    private function registerUser(int $telegramId): void
    {
        TelegramUser::create([
            'telegram_id' => $telegramId,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function textUpdate(int $updateId, int $telegramId, string $text): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $telegramId, 'first_name' => 'Budi'],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => $text,
            ],
        ];
    }
}
