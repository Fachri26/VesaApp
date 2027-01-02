<?php

namespace Tests\Feature\Telegram;

use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Services\Telegram\Guards\NonTextGuard;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NonTextMediaRejectionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-webhook-uji-bukan-rahasia';

    private int $pipelineCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.webhook_secret_previous' => null,
            'telegram.mode' => 'webhook',
        ]);

        $this->app->instance(MessagePipeline::class, new class($this) implements MessagePipeline
        {
            public function __construct(private readonly NonTextMediaRejectionTest $test) {}

            public function process(IncomingMessage $message): void
            {
                $this->test->pipelineCalled();
            }
        });

        TelegramUser::create([
            'telegram_id' => 1001,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);
    }

    public function pipelineCalled(): void
    {
        $this->pipelineCalls++;
    }

    public function test_foto_dengan_caption_dan_voice_note_ditolak_tanpa_unduh_simpan_atau_ai(): void
    {
        $beforeFiles = $this->filesUnder(storage_path('app'));

        $photoUpdate = [
            'update_id' => 9001,
            'message' => [
                'message_id' => 501,
                'from' => ['id' => 1001, 'is_bot' => false, 'first_name' => 'Pengirim'],
                'chat' => ['id' => 1001, 'type' => 'private'],
                'date' => 1_797_000_000,
                'photo' => [
                    ['file_id' => 'FILE-ID-RAHASIA-FOTO', 'file_unique_id' => 'UNIK-FOTO', 'width' => 90, 'height' => 90],
                    ['file_id' => 'FILE-ID-RAHASIA-BESAR', 'file_unique_id' => 'UNIK-BESAR', 'width' => 800, 'height' => 800],
                ],
                'caption' => 'Caption rahasia foto unit',
            ],
        ];

        $voiceUpdate = [
            'update_id' => 9002,
            'message' => [
                'message_id' => 502,
                'from' => ['id' => 1001, 'is_bot' => false, 'first_name' => 'Pengirim'],
                'chat' => ['id' => 1001, 'type' => 'private'],
                'date' => 1_797_000_000,
                'voice' => ['file_id' => 'FILE-ID-RAHASIA-VOICE', 'file_unique_id' => 'UNIK-VOICE', 'duration' => 5],
            ],
        ];

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $photoUpdate, $headers)->assertOk()->assertExactJson(['ok' => true]);
        $this->postJson('/telegram/webhook', $voiceUpdate, $headers)->assertOk()->assertExactJson(['ok' => true]);

        $photo = IncomingMessage::query()->where('update_id', 9001)->firstOrFail();
        $voice = IncomingMessage::query()->where('update_id', 9002)->firstOrFail();

        $this->assertSame('photo', $photo->update_kind);
        $this->assertSame('voice', $voice->update_kind);

        foreach ([$photo, $voice] as $message) {
            $this->assertTrue(app(MessageProcessor::class)->process($message->id));
            $this->assertFalse(app(MessageProcessor::class)->process($message->id));

            $fresh = IncomingMessage::query()->findOrFail($message->id);
            $this->assertSame('dilewati', $fresh->status->value);
            $this->assertSame('media_tidak_didukung', $fresh->last_error);
            $this->assertNull($fresh->raw_text);
            $this->assertNull($fresh->callback_data);
            $this->assertNotNull($fresh->processed_at);

            $serialized = json_encode((array) $fresh, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('FILE-ID-RAHASIA', $serialized);
            $this->assertStringNotContainsString('Caption rahasia', $serialized);

            $outbound = DB::table('outbound_messages')
                ->where('idempotency_key', "nontext:{$message->update_id}")
                ->get();
            $this->assertCount(1, $outbound);
            $payload = json_decode((string) $outbound->first()->payload, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(NonTextGuard::REPLY, $payload['text']);
            $this->assertStringContainsString('belum didukung', $payload['text']);
        }

        $this->assertSame(2, DB::table('outbound_messages')->count());
        $this->assertSame(0, $this->pipelineCalls);
        $this->assertDatabaseCount('parse_results', 0);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('units', 0);

        $this->assertSame($beforeFiles, $this->filesUnder(storage_path('app')));
        foreach ([
            storage_path('app/private/units'),
            storage_path('app/private/media'),
            storage_path('app/public/media'),
        ] as $path) {
            $this->assertDirectoryDoesNotExist($path);
        }
    }

    public function test_album_media_dicatat_dilewati_dan_dibalas_paling_banyak_satu_per_update(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        foreach ([9101, 9102] as $index => $updateId) {
            $update = [
                'update_id' => $updateId,
                'message' => [
                    'message_id' => 600 + $index,
                    'from' => ['id' => 1001, 'is_bot' => false, 'first_name' => 'Pengirim'],
                    'chat' => ['id' => 1001, 'type' => 'private'],
                    'date' => 1_797_000_000,
                    'media_group_id' => 'album-uji',
                    'photo' => [
                        ['file_id' => 'FILE-ID-ALBUM-'.$index, 'file_unique_id' => 'UNIK-ALBUM-'.$index, 'width' => 100, 'height' => 100],
                    ],
                ],
            ];

            $this->postJson('/telegram/webhook', $update, $headers)->assertOk();

            $message = IncomingMessage::query()->where('update_id', $updateId)->firstOrFail();
            $this->assertTrue(app(MessageProcessor::class)->process($message->id));
            $this->assertFalse(app(MessageProcessor::class)->process($message->id));

            $fresh = IncomingMessage::query()->findOrFail($message->id);
            $this->assertSame('dilewati', $fresh->status->value);
            $this->assertSame('media_tidak_didukung', $fresh->last_error);

            $this->assertSame(1, DB::table('outbound_messages')
                ->where('idempotency_key', "nontext:{$updateId}")
                ->count());
        }

        $this->assertSame(2, DB::table('outbound_messages')->count());
        $this->assertSame(0, $this->pipelineCalls);
    }

    public function test_available_at_dibulatkan_ke_bawah_detik_bukan_ke_depan(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00.750000', 'UTC'));

        try {
            $update = [
                'update_id' => 9301,
                'message' => [
                    'message_id' => 801,
                    'from' => ['id' => 1001, 'is_bot' => false, 'first_name' => 'Pengirim'],
                    'chat' => ['id' => 1001, 'type' => 'private'],
                    'date' => 1_797_000_000,
                    'photo' => [
                        ['file_id' => 'FILE-ID-UJI', 'file_unique_id' => 'UNIK-UJI', 'width' => 100, 'height' => 100],
                    ],
                ],
            ];

            $this->postJson('/telegram/webhook', $update, [
                'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
            ])->assertOk();

            $availableAt = (string) DB::table('pesan_masuk')->where('update_id', 9301)->value('available_at');
            $this->assertStringStartsWith('2026-12-24 10:00:00', $availableAt);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pesan_teks_biasa_tetap_diproses_pipeline(): void
    {
        $update = [
            'update_id' => 9201,
            'message' => [
                'message_id' => 701,
                'from' => ['id' => 1001, 'is_bot' => false, 'first_name' => 'Pengirim'],
                'chat' => ['id' => 1001, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => 'Jadwal besok jam 9',
            ],
        ];

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk();

        $message = IncomingMessage::query()->where('update_id', 9201)->firstOrFail();
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        $fresh = IncomingMessage::query()->findOrFail($message->id);
        $this->assertSame('selesai', $fresh->status->value);
        $this->assertNull($fresh->last_error);
        $this->assertSame(1, $this->pipelineCalls);
        $this->assertSame(0, DB::table('outbound_messages')->where('idempotency_key', 'like', 'nontext:%')->count());
    }

    /**
     * @return list<string>
     */
    private function filesUnder(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = array_map(
            static fn ($file): string => str_replace('\\', '/', $file->getPathname()),
            File::allFiles($directory),
        );

        sort($files);

        return $files;
    }
}
