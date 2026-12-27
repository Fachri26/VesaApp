<?php

namespace Tests\Acceptance\Support;

use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\MessageProcessor;
use Database\Seeders\AcceptanceFixtureSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

abstract class AcceptanceTestCase extends TestCase
{
    use AcceptanceHelpers;
    use WibClock;

    private static bool $schemaReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('private');
        $this->configureConnections();

        if (! self::$schemaReady) {
            $this->runMigrationsAsMigrator();
            self::$schemaReady = true;
        }

        $this->resetDatabase();
        $this->seed(AcceptanceFixtureSeeder::class);
    }

    protected function tearDown(): void
    {
        $this->unfreezeWib();
        $this->cleanupAcceptanceTempDirs();
        parent::tearDown();
    }

    protected function configureConnections(): void
    {
        $base = config('database.connections.pgsql');

        $adminUser = $this->envValue('DB_ADMIN_USERNAME') ?? $this->envValue('DB_USERNAME') ?? 'vesa_migrator';
        $adminPassword = $this->envValue('DB_ADMIN_PASSWORD') ?? $this->envValue('DB_PASSWORD') ?? 'vesa_migrator_dev';
        $appUser = $this->envValue('DB_APP_USERNAME') ?? 'vesa_app';
        $appPassword = $this->envValue('DB_APP_PASSWORD') ?? 'vesa_app_dev';

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.username' => $appUser,
            'database.connections.pgsql.password' => $appPassword,
            'database.connections.pgsql_admin' => array_replace($base, [
                'username' => $adminUser,
                'password' => $adminPassword,
            ]),
        ]);

        DB::purge('pgsql');
        DB::purge('pgsql_admin');
        DB::setDefaultConnection('pgsql');
    }

    protected function envValue(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    protected function adminDb(): \Illuminate\Database\ConnectionInterface
    {
        return DB::connection('pgsql_admin');
    }

    protected function runMigrationsAsMigrator(): void
    {
        $admin = config('database.connections.pgsql_admin');
        $env = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => '',
            'DB_HOST' => (string) $admin['host'],
            'DB_PORT' => (string) $admin['port'],
            'DB_DATABASE' => (string) $admin['database'],
            'DB_USERNAME' => (string) $admin['username'],
            'DB_PASSWORD' => (string) ($admin['password'] ?? ''),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];

        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'migrate:fresh', '--force', '--no-interaction'],
            base_path(),
            $env,
        );
        $process->setTimeout(180);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(
                "migrate:fresh dengan peran migrasi gagal:\n".$process->getOutput()."\n".$process->getErrorOutput(),
            );
        }
    }

    protected function resetDatabase(): void
    {
        $admin = $this->adminDb();
        $tables = $admin->select(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename NOT IN ('migrations', 'prayer_times') ORDER BY tablename",
        );

        if ($tables === []) {
            return;
        }

        $quoted = array_map(
            static fn (object $row): string => '"'.str_replace('"', '""', (string) $row->tablename).'"',
            $tables,
        );

        $admin->statement('TRUNCATE TABLE '.implode(', ', $quoted).' RESTART IDENTITY CASCADE');
    }

    protected function admin(string $email = 'admin@contoh.test', string $role = 'admin'): User
    {
        return User::query()->create([
            'name' => $role === 'admin' ? 'Admin Uji' : 'Developer Uji',
            'email' => $email,
            'role' => $role,
        ]);
    }

    protected function client(string $name = 'Bu Contoh', string $type = 'perorangan'): Client
    {
        return Client::query()->firstOrCreate(
            ['name' => $name],
            [
                'type' => $type,
                'address' => 'Jl. Melati No. 7',
                'default_due_days' => 7,
                'merged_into_id' => null,
                'archived_at' => null,
            ],
        );
    }

    protected function activeTelegramUser(int $telegramId = 1001): TelegramUser
    {
        return TelegramUser::query()->create([
            'telegram_id' => $telegramId,
            'chat_name' => 'Teknisi Uji',
            'started_at' => now('UTC'),
            'revoked_at' => null,
        ]);
    }

    protected function registerTelegramUser(int $telegramId = 1001): TelegramUser
    {
        return TelegramUser::query()->create([
            'telegram_id' => $telegramId,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);
    }

    protected function bindChannel(): RecordingTelegramChannel
    {
        $channel = new RecordingTelegramChannel;
        $this->app->instance(ChannelInterface::class, $channel);

        return $channel;
    }

    protected function bindAi(array $byRawText): RecordedAiAdapter
    {
        $adapter = RecordedAiAdapter::fromRawTexts($byRawText);
        $this->app->instance(AiParser::class, $adapter);
        $this->flushRouteControllers();

        return $adapter;
    }

    protected function flushRouteControllers(): void
    {
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function aiEntry(string $jenis, array $overrides = []): array
    {
        $schema = app(ParseResultSchema::class);
        $entry = $schema->emptyEntry($jenis);
        $entry['keyakinan'] = [
            'jenis' => 0.95,
            'klien' => 0.9,
            'tanggal' => 0.8,
            'waktu' => 0.8,
            'nominal' => 0.95,
            'kategori' => 0.9,
            'keseluruhan' => 0.9,
        ];

        return array_replace_recursive($entry, $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function scheduleEntry(array $overrides = []): array
    {
        return $this->aiEntry('jadwal', array_replace_recursive([
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
            'masalah' => 'servis laptop',
            'pekerjaan' => 'laptop_komputer',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function expenseEntry(array $overrides = []): array
    {
        return $this->aiEntry('pengeluaran', $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (980000 + $sequence);
        $sequence++;

        $data = array_merge([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 10,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => 'Halo',
            'content_hash' => null,
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC')->subMinute()->format('Y-m-d H:i:sP'),
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ], $overrides);

        $id = DB::table('pesan_masuk')->insertGetId($data);

        return IncomingMessage::query()->findOrFail($id);
    }

    protected function process(IncomingMessage $message): void
    {
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));
    }

    protected function runCallback(string $data, int $messageId = 600, int $telegramId = 1001): IncomingMessage
    {
        $callback = $this->incoming([
            'telegram_id' => $telegramId,
            'chat_id' => $telegramId,
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => $messageId,
            'callback_data' => $data,
            'callback_query_id' => 'cbq-'.$messageId.'-'.substr(md5($data), 0, 8),
            'raw_text' => null,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);

        (new ProcessCallbackQuery($callback->id))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );

        return $callback;
    }

    /**
     * @return array<string, mixed>
     */
    protected function outboundPayload(string $key): array
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', $key)->first();
        $this->assertNotNull($row, "Outbound {$key} tidak ditemukan.");

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    }

    protected function answerText(int $messageId): ?string
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', "answer:cb:{$messageId}")->first();

        if ($row === null) {
            return null;
        }

        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return $payload['text'] ?? null;
    }

    /**
     * @return array<string, string>
     */
    protected function childEnv(): array
    {
        $db = config('database.connections.pgsql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => '',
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
    }

    /**
     * @return list<string>
     */
    protected function forbiddenBrowserKeys(): array
    {
        return [
            'password',
            'remember_token',
            'token',
            'secret',
            'api_key',
            'cost',
            'margin',
            'margin_percent',
            'snapshots',
            'raw_text',
            'masked_text',
        ];
    }
}
