<?php

namespace Tests\Feature\Conflicts;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Jobs\ProcessCallbackQuery;
use App\Models\ConflictCase;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\TelegramUser;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Conflicts\Detection\ContentHash;
use App\Services\Conflicts\Detection\DuplicatePasteDetector;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Settings\Settings;
use App\Services\Settings\SettingsRepository;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\UpdateIntake;
use Carbon\CarbonImmutable;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Feature\Acceptance\F1\F1AcceptanceHelpers;
use Tests\TestCase;

class DetectionTest extends TestCase
{
    use F1AcceptanceHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->seed(ExpenseCategorySeeder::class);
        app(SettingsRepository::class)->seedDefaults();

        DB::table('settings')->updateOrInsert(
            ['key' => 'parser.technician_names'],
            ['value' => json_encode(['Teknisi'], JSON_THROW_ON_ERROR)],
        );

        $this->freezeAt('2026-12-24 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->unfreeze();
        parent::tearDown();
    }

    public function test_k7_duplicate_paste_within_24_hours_is_ignored_with_existing_code_and_resolved_case(): void
    {
        $this->client('Bu X');
        $raw = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $hash = ContentHash::hash($raw);
        $this->bindAi([$raw => $this->scheduleEntry()]);

        $first = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 101,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($first);

        $schedule = Schedule::query()->sole();
        $this->assertMatchesRegularExpression('/^J-\d+$/', $schedule->code);
        $code = $schedule->code;

        $this->freezeAt('2026-12-24 11:00:00');

        $second = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 102,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame('selesai', $second->fresh()->status->value);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseCount('parse_results', 1);

        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertSame("Sudah tercatat sebagai {$code}", $reply['text']);
        $this->assertSame([], $reply['buttons'] ?? []);

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K7, $case->kind);
        $this->assertSame(EntryType::Schedule, $case->entry_type);
        $this->assertSame($schedule->id, $case->entry_id);
        $this->assertSame('A', $case->chosen_option);
        $this->assertNotNull($case->resolved_at);
        $this->assertNull($case->resolved_by);
        $this->assertNull($case->resolved_by_telegram_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_opened')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());
    }

    public function test_k7_same_text_after_25_hours_is_processed_normally(): void
    {
        $this->client('Bu X');
        $raw = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $hash = ContentHash::hash($raw);
        $this->bindAi([$raw => $this->scheduleEntry()]);

        $first = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 201,
            'received_at' => now('UTC')->subHours(25)->format('Y-m-d H:i:sP'),
        ]);
        $this->process($first);

        $firstCode = Schedule::query()->sole()->code;
        $this->assertMatchesRegularExpression('/^J-\d+$/', $firstCode);

        $second = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 202,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(2, Schedule::query()->count());
        $secondCode = Schedule::query()->orderByDesc('id')->firstOrFail()->code;
        $this->assertNotSame($firstCode, $secondCode);
        $this->assertDatabaseCount('conflict_cases', 0);

        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertStringContainsString('Jadwal tersimpan', $reply['text']);
        $this->assertStringContainsString($secondCode, $reply['text']);
        $this->assertStringNotContainsString('Sudah tercatat', $reply['text']);
    }

    public function test_k7_duplicate_without_old_entry_replies_sudah_tercatat(): void
    {
        $raw = '[12/24, 10:00] Teknisi: catatan saja';
        $hash = ContentHash::hash($raw);

        $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 301,
            'received_at' => now('UTC')->subMinutes(30)->format('Y-m-d H:i:sP'),
        ]);

        $second = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 302,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertSame('Sudah tercatat', $reply['text']);

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K7, $case->kind);
        $this->assertSame(EntryType::Message, $case->entry_type);
        $this->assertSame('A', $case->chosen_option);
    }

    public function test_duplicate_paste_detector_excludes_same_message_id_and_older_than_24_hours(): void
    {
        $hash = ContentHash::hash('teks sama');
        $old = $this->incoming([
            'raw_text' => 'teks sama',
            'content_hash' => $hash,
            'message_id' => 400,
            'received_at' => now('UTC')->subHours(2)->format('Y-m-d H:i:sP'),
        ]);

        $detector = app(DuplicatePasteDetector::class);

        $sameMessageId = $this->incoming([
            'raw_text' => 'teks sama',
            'content_hash' => $hash,
            'message_id' => 400,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->assertNull($detector->detect($sameMessageId));
        DB::table('pesan_masuk')->where('id', $sameMessageId->id)->delete();

        $fresh = $this->incoming([
            'raw_text' => 'teks sama',
            'content_hash' => $hash,
            'message_id' => 401,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $match = $detector->detect($fresh);
        $this->assertNotNull($match);
        $this->assertSame((int) $old->id, $match->messageId);
        $this->assertSame((int) $old->update_id, $match->updateId);

        $tooOld = $this->incoming([
            'raw_text' => 'teks sama',
            'content_hash' => $hash,
            'message_id' => 402,
            'received_at' => now('UTC')->addHours(25)->format('Y-m-d H:i:sP'),
        ]);
        $this->assertNull($detector->detect($tooOld));
    }

    public function test_content_hash_normalizes_nfc_and_whitespace_but_keeps_case_and_update_intake_uses_it(): void
    {
        $messy = "  Jadwal\u{00A0}besok   jam 9  ";
        $clean = 'Jadwal besok jam 9';

        $this->assertSame(ContentHash::normalize($clean), ContentHash::normalize($messy));
        $this->assertSame(ContentHash::hash($clean), ContentHash::hash($messy));
        $this->assertNotSame(ContentHash::hash($clean), ContentHash::hash('jadwal besok jam 9'));

        TelegramUser::create([
            'telegram_id' => 1001,
            'chat_name' => 'Teknisi Uji',
            'started_at' => null,
            'revoked_at' => null,
        ]);

        $message = app(UpdateIntake::class)->handle($this->textUpdate(7001, 1001, $messy));

        $this->assertNotNull($message);
        $this->assertSame(ContentHash::hash($messy), $message->content_hash);
    }

    public function test_k7_option_b_is_unavailable_and_telegram_actor_is_recorded_in_resolved_by_telegram_id(): void
    {
        $service = app(ConflictCaseService::class);
        $case = $service->open(
            ConflictKind::K7,
            EntryType::Message,
            99,
            ['duplicate_message_id' => 99],
            null,
            '1001',
        );

        try {
            $service->resolve($case->id, 'B', '1001');
            $this->fail('Opsi B K7 seharusnya belum tersedia.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('belum tersedia', $exception->getMessage());
        }

        $fresh = $case->fresh();
        $this->assertNull($fresh->chosen_option);
        $this->assertNull($fresh->resolved_at);
        $this->assertNull($fresh->resolved_by_telegram_id);

        $resolved = $service->resolve($case->id, 'A', '1001');
        $this->assertSame('A', $resolved->chosen_option);
        $this->assertNull($resolved->resolved_by);
        $this->assertSame(1001, $resolved->resolved_by_telegram_id);
        $this->assertNotNull($resolved->resolved_at);
    }

    public function test_k7_option_c_asks_with_buttons_and_callback_resolves_with_telegram_id(): void
    {
        $this->client('Bu X');
        Settings::set('conflict.K7', 'C', 'admin@contoh.test');
        $raw = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $hash = ContentHash::hash($raw);
        $this->bindAi([$raw => $this->scheduleEntry()]);

        $first = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 501,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($first);
        $code = Schedule::query()->sole()->code;

        $this->freezeAt('2026-12-24 11:00:00');

        $second = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => 502,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString("sudah tercatat sebagai {$code}", $question['text']);
        $this->assertSame(
            ["c:{$confirmation->id}:pilih:a", "c:{$confirmation->id}:pilih:b"],
            array_column($question['buttons'][0], 'callback_data'),
        );

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K7, $case->kind);
        $this->assertNull($case->resolved_at);

        $callback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:pilih:a",
            'callback_query_id' => 'cbq-k7',
            'raw_text' => null,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        (new ProcessCallbackQuery($callback->id))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );

        $resolved = $case->fresh();
        $this->assertSame('A', $resolved->chosen_option);
        $this->assertSame(1001, $resolved->resolved_by_telegram_id);
        $this->assertNull($resolved->resolved_by);
        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertSame(
            "Sudah tercatat sebagai {$code}",
            $this->outboundPayload("confirm:{$confirmation->id}:edit")['text'],
        );
        $this->assertDatabaseCount('schedules', 1);
    }

    private function process(IncomingMessage $message): void
    {
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));
    }

    /**
     * @param  array<string, array<string, mixed>>  $byRawText
     */
    private function bindAi(array $byRawText): void
    {
        $technicians = ['Teknisi'];
        $clients = DB::table('clients')
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->get(['id', 'name', 'address']);

        $knownClients = [];
        $addresses = [];

        foreach ($clients as $client) {
            $knownClients[(int) $client->id] = (string) $client->name;

            if (is_string($client->address) && trim($client->address) !== '') {
                $addresses[] = trim($client->address);
            }
        }

        $responses = [];
        $headers = app(ConversationHeaderParser::class);
        $masker = app(Masker::class);

        foreach ($byRawText as $raw => $entry) {
            $conversation = $headers->parse(
                $raw,
                new HeaderContext(CarbonImmutable::now('UTC'), $technicians),
            );
            $masked = $masker->maskForAi(
                $conversation,
                new MaskContext($knownClients, array_values(array_unique($addresses)), $technicians),
            );
            $responses[FakeAiParser::keyFor($masked)] = ['entries' => [$entry]];
        }

        $this->app->instance(
            AiParser::class,
            new FakeAiParser(app(ParseResultSchema::class), $responses),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleEntry(): array
    {
        return $this->aiEntry('jadwal', [
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
            'masalah' => 'servis laptop',
            'pekerjaan' => 'laptop_komputer',
        ]);
    }
}
