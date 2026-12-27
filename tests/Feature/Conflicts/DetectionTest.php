<?php

namespace Tests\Feature\Conflicts;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Jobs\ProcessCallbackQuery;
use App\Models\ConflictCase;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\TelegramUser;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Conflicts\Detection\ContentHash;
use App\Services\Conflicts\Detection\DuplicatePasteDetector;
use App\Services\Conflicts\Detection\SimilarityDetector;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Parser\Time\ConversationContext;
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

    public function test_k7_option_b_records_replay_preview_marker_and_telegram_actor_is_recorded_in_resolved_by_telegram_id(): void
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

        $resolved = $service->resolve($case->id, 'B', '1001');
        $this->assertSame('B', $resolved->chosen_option);
        $this->assertNull($resolved->resolved_by);
        $this->assertSame(1001, $resolved->resolved_by_telegram_id);
        $this->assertNotNull($resolved->resolved_at);
        $this->assertTrue($resolved->proposed['replay_handled'] ?? false);
        $this->assertSame('tidak_ada_entri', $resolved->proposed['result_action'] ?? null);

        $other = $service->open(
            ConflictKind::K7,
            EntryType::Message,
            100,
            ['duplicate_message_id' => 100],
            null,
            '1001',
        );
        $resolvedA = $service->resolve($other->id, 'A', '1001');
        $this->assertSame('A', $resolvedA->chosen_option);
        $this->assertNull($resolvedA->resolved_by);
        $this->assertSame(1001, $resolvedA->resolved_by_telegram_id);
        $this->assertNotNull($resolvedA->resolved_at);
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

    public function test_k1_schedule_asks_three_buttons_and_ubah_lama_raises_old_version_without_new_entry(): void
    {
        $client = $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $rawTwo = '[12/24, 10:05] Teknisi: Bu X minta servis laptop besok jam 11';
        $this->bindAi([
            $rawOne => $this->scheduleEntry(),
            $rawTwo => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $first = $this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 601,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($first);
        $old = Schedule::query()->sole();
        $this->assertSame(1, $old->version);

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 602,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(1, Schedule::query()->count());
        $confirmation = DB::table('pending_confirmations')->sole();
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $buttons = $question['buttons'][0];
        $this->assertSame(
            ['Ubah jadwal lama', 'Tambah jadwal baru', 'Abaikan'],
            array_column($buttons, 'text'),
        );
        $this->assertSame(
            [
                "c:{$confirmation->id}:pilih:ubah",
                "c:{$confirmation->id}:pilih:tambah",
                "c:{$confirmation->id}:pilih:abaikan",
            ],
            array_column($buttons, 'callback_data'),
        );

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K1, $case->kind);
        $this->assertSame(EntryType::Schedule, $case->entry_type);
        $this->assertSame($old->id, $case->entry_id);
        $this->assertNull($case->resolved_at);

        $this->runCallback("c:{$confirmation->id}:pilih:ubah", 602);

        $updated = $old->fresh();
        $this->assertSame(2, $updated->version);
        $this->assertSame($client->id, $updated->client_id);
        $this->assertSame(1, Schedule::query()->count());
        $resolved = $case->fresh();
        $this->assertSame('A', $resolved->chosen_option);
        $this->assertSame(1001, $resolved->resolved_by_telegram_id);
        $this->assertNotNull($resolved->resolved_at);
    }

    public function test_k1_schedule_tambah_baru_creates_new_entry_and_abaikan_does_nothing(): void
    {
        $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $rawTwo = '[12/24, 10:05] Teknisi: Bu X minta servis laptop besok jam 11';
        $rawThree = '[12/24, 10:06] Teknisi: Bu X minta servis laptop besok jam 12';
        $this->bindAi([
            $rawOne => $this->scheduleEntry(),
            $rawTwo => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
            $rawThree => $this->scheduleEntry(['waktu' => ['teks' => 'jam 12', 'bubble_index' => 0]]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 611,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $old = Schedule::query()->sole();

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 612,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);
        $confirmation = DB::table('pending_confirmations')->sole();
        $this->runCallback("c:{$confirmation->id}:pilih:tambah", 612);

        $this->assertSame(2, Schedule::query()->count());
        $this->assertSame(1, $old->fresh()->version);
        $case = ConflictCase::query()->sole();
        $this->assertSame('B', $case->fresh()->chosen_option);
        $this->assertSame('tambah', $case->fresh()->proposed['result_action']);

        $this->freezeAt('2026-12-24 10:10:00');
        $third = $this->incoming([
            'raw_text' => $rawThree,
            'message_id' => 613,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($third);
        $confirmationId = (int) DB::table('pending_confirmations')->where('state', 'menunggu')->value('id');
        $this->runCallback("c:{$confirmationId}:pilih:abaikan", 613);

        $this->assertSame(2, Schedule::query()->count());
        $latestCase = ConflictCase::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('C', $latestCase->chosen_option);
    }

    public function test_k1_manual_admin_edited_old_schedule_redirects_to_k2_without_overwrite(): void
    {
        $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $rawTwo = '[12/24, 10:05] Teknisi: Bu X minta servis laptop besok jam 11';
        $this->bindAi([
            $rawOne => $this->scheduleEntry(),
            $rawTwo => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 621,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $old = Schedule::query()->sole();
        DB::table('entry_versions')->insert([
            'entry_type' => 'schedule',
            'entry_id' => $old->id,
            'version' => 2,
            'parse_result_id' => null,
            'data' => json_encode(['id' => $old->id], JSON_THROW_ON_ERROR),
            'source' => 'admin',
            'created_at' => now('UTC'),
        ]);

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 622,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, $old->fresh()->version);
        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K2, $case->kind);
        $this->assertSame($old->id, $case->entry_id);
        $this->assertNull($case->resolved_at);
        $this->assertDatabaseCount('pending_confirmations', 0);
        $this->assertStringContainsString('K2', $this->outboundPayload("entry:{$second->update_id}:reply")['text']);
    }

    public function test_k1_schedule_option_b_auto_updates_old_and_undo_restores_new_version(): void
    {
        $this->client('Bu X');
        Settings::set('conflict.K1', 'B', 'admin@contoh.test');
        $rawOne = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $rawTwo = '[12/24, 10:05] Teknisi: Bu X minta servis laptop besok jam 11';
        $this->bindAi([
            $rawOne => $this->scheduleEntry(),
            $rawTwo => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 631,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $old = Schedule::query()->sole();
        $oldStart = $old->starts_at?->toIso8601String();

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 632,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(2, $old->fresh()->version);
        $this->assertNotSame($oldStart, $old->fresh()->starts_at?->toIso8601String());
        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertSame('Batalkan', $reply['buttons'][0][0]['text']);
        $undoId = (int) DB::table('pending_confirmations')->where('state', 'menunggu')->value('id');

        $this->runCallback("c:{$undoId}:batal", 632);

        $restored = $old->fresh();
        $this->assertSame(3, $restored->version);
        $this->assertSame($oldStart, $restored->starts_at?->toIso8601String());
        $this->assertSame(3, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $old->id)->count());
    }

    public function test_k1_schedule_option_c_saves_waiting_confirmation_and_opens_case(): void
    {
        $this->client('Bu X');
        Settings::set('conflict.K1', 'C', 'admin@contoh.test');
        $rawOne = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $rawTwo = '[12/24, 10:05] Teknisi: Bu X minta servis laptop besok jam 11';
        $this->bindAi([
            $rawOne => $this->scheduleEntry(),
            $rawTwo => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 641,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $old = Schedule::query()->sole();

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 642,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(2, Schedule::query()->count());
        $this->assertSame(1, $old->fresh()->version);
        $new = Schedule::query()->orderByDesc('id')->firstOrFail();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('menunggu_konfirmasi', $new->status->value);
        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K1, $case->kind);
        $this->assertSame($new->id, $case->entry_id);
        $this->assertNull($case->resolved_at);
        $this->assertStringContainsString(
            'Jadwal menunggu konfirmasi',
            $this->outboundPayload("entry:{$second->update_id}:reply")['text'],
        );
    }

    public function test_k1_expense_asks_expense_buttons_and_ignores_empty_item_name(): void
    {
        $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: beli sparepart 250rb buat Bu X';
        $rawTwo = '[12/24, 10:05] Teknisi: beli sparepart lagi 250rb buat Bu X';
        $this->bindAi([
            $rawOne => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'sparepart',
            ]),
            $rawTwo => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'Spare Part!',
            ]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 651,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $this->assertSame(1, Expense::query()->count());

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 652,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(1, Expense::query()->count());
        $confirmation = DB::table('pending_confirmations')->sole();
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertSame(
            ['Ubah pengeluaran lama', 'Tambah baru', 'Abaikan'],
            array_column($question['buttons'][0], 'text'),
        );

        $confirmationId = (int) $confirmation->id;
        $this->runCallback("c:{$confirmationId}:pilih:abaikan", 652);
        $this->assertSame(1, Expense::query()->count());

        Settings::set('conflict.criteria.K1', ['item_similarity' => 1.0], 'admin@contoh.test');
        $detector = app(SimilarityDetector::class);
        $ctx = ConversationContext::fromConversation(
            app(ConversationHeaderParser::class)->parse($rawTwo, new HeaderContext(CarbonImmutable::now('UTC'), ['Teknisi'])),
            CarbonImmutable::now('UTC'),
        );
        $this->assertNotNull($detector->detect([
            'jenis' => 'pengeluaran',
            'amount' => 250000,
            'tanggal_wib' => '2026-12-24',
            'item_name' => 'sparepart',
        ], [], $ctx));

        $ctxEmpty = ConversationContext::fromConversation(
            app(ConversationHeaderParser::class)->parse($rawTwo, new HeaderContext(CarbonImmutable::now('UTC'), ['Teknisi'])),
            CarbonImmutable::now('UTC'),
        );
        $this->assertNull($detector->detect([
            'jenis' => 'pengeluaran',
            'amount' => 250000,
            'tanggal_wib' => '2026-12-24',
            'item_name' => '',
        ], [], $ctxEmpty));
    }

    public function test_k6_asks_ganda_and_abaikan_does_not_save(): void
    {
        $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: beli kabel hdmi 250rb kategori sparepart';
        $rawTwo = '[12/24, 10:05] Teknisi: beli lampu led 250rb kategori sparepart';
        $this->bindAi([
            $rawOne => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'kabel hdmi',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
            $rawTwo => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'lampu led',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 661,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $this->assertSame(1, Expense::query()->count());

        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 662,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(1, Expense::query()->count());
        $confirmation = DB::table('pending_confirmations')->sole();
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString('Ganda?', $question['text']);
        $this->assertSame(['Simpan lagi', 'Abaikan'], array_column($question['buttons'][0], 'text'));
        $this->assertSame(
            ["c:{$confirmation->id}:pilih:simpan", "c:{$confirmation->id}:pilih:abaikan"],
            array_column($question['buttons'][0], 'callback_data'),
        );

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K6, $case->kind);
        $this->assertSame(EntryType::Expense, $case->entry_type);
        $this->assertNull($case->resolved_at);

        $this->runCallback("c:{$confirmation->id}:pilih:abaikan", 662);

        $this->assertSame(1, Expense::query()->count());
        $resolved = $case->fresh();
        $this->assertSame('B', $resolved->chosen_option);
        $this->assertSame(1001, $resolved->resolved_by_telegram_id);
        $this->assertNull($resolved->resolved_by);
        $this->assertSame('abaikan', $resolved->proposed['result_action'] ?? null);
        $this->assertNotNull($resolved->resolved_at);
    }

    public function test_k6_simpan_lagi_saves_expense_after_question(): void
    {
        $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: beli kabel hdmi 250rb kategori sparepart';
        $rawTwo = '[12/24, 10:05] Teknisi: beli lampu led 250rb kategori sparepart';
        $this->bindAi([
            $rawOne => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'kabel hdmi',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
            $rawTwo => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'lampu led',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 671,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $this->process($this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 672,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->runCallback("c:{$confirmation->id}:pilih:simpan", 672);

        $this->assertSame(2, Expense::query()->count());
        $new = Expense::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(250000, (int) $new->amount);
        $case = ConflictCase::query()->sole();
        $this->assertSame('A', $case->chosen_option);
        $this->assertSame(1001, $case->resolved_by_telegram_id);
        $this->assertSame('simpan', $case->proposed['result_action'] ?? null);
        $this->assertSame($new->code, $case->proposed['result_code'] ?? null);
        $this->assertStringContainsString(
            'disimpan',
            $this->outboundPayload("confirm:{$confirmation->id}:edit")['text'],
        );
    }

    public function test_k6_option_b_saves_expense_and_opens_case_for_review(): void
    {
        $this->client('Bu X');
        Settings::set('conflict.K6', 'B', 'admin@contoh.test');
        $rawOne = '[12/24, 10:00] Teknisi: beli kabel hdmi 250rb kategori sparepart';
        $rawTwo = '[12/24, 10:05] Teknisi: beli lampu led 250rb kategori sparepart';
        $this->bindAi([
            $rawOne => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'kabel hdmi',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
            $rawTwo => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'lampu led',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 681,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 682,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(2, Expense::query()->count());
        $new = Expense::query()->orderByDesc('id')->firstOrFail();
        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K6, $case->kind);
        $this->assertSame(EntryType::Expense, $case->entry_type);
        $this->assertSame($new->id, $case->entry_id);
        $this->assertNull($case->resolved_at);
        $this->assertNull($case->chosen_option);
        $this->assertSame($new->id, $case->proposed['saved_new_entry_id'] ?? null);
        $this->assertDatabaseCount('pending_confirmations', 0);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_opened')->count());
        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertStringContainsString('Ditandai kemungkinan ganda', $reply['text']);
    }

    public function test_k6_option_c_rejects_without_saving(): void
    {
        $this->client('Bu X');
        Settings::set('conflict.K6', 'C', 'admin@contoh.test');
        $rawOne = '[12/24, 10:00] Teknisi: beli kabel hdmi 250rb kategori sparepart';
        $rawTwo = '[12/24, 10:05] Teknisi: beli lampu led 250rb kategori sparepart';
        $this->bindAi([
            $rawOne => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'kabel hdmi',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
            $rawTwo => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'lampu led',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 691,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $second = $this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 692,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame(1, Expense::query()->count());
        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K6, $case->kind);
        $this->assertSame('C', $case->chosen_option);
        $this->assertSame(1001, $case->resolved_by_telegram_id);
        $this->assertNotNull($case->resolved_at);
        $this->assertStringContainsString(
            'ditolak otomatis',
            $this->outboundPayload("entry:{$second->update_id}:reply")['text'],
        );
    }

    public function test_k6_ignores_different_category_and_respects_window_days(): void
    {
        $this->client('Bu X');
        $rawOne = '[12/24, 10:00] Teknisi: beli kabel hdmi 250rb kategori sparepart';
        $rawTwo = '[12/24, 10:05] Teknisi: beli lampu led 250rb kategori lain-lain';
        $this->bindAi([
            $rawOne => $this->expenseEntry([
                'kategori' => 'sparepart',
                'nama_barang' => 'kabel hdmi',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
            $rawTwo => $this->expenseEntry([
                'kategori' => 'lain-lain',
                'nama_barang' => 'lampu led',
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            ]),
        ]);

        $this->process($this->incoming([
            'raw_text' => $rawOne,
            'message_id' => 701,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));
        $this->process($this->incoming([
            'raw_text' => $rawTwo,
            'message_id' => 702,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]));

        $this->assertSame(2, Expense::query()->count());
        $this->assertDatabaseCount('conflict_cases', 0);

        $detector = app(SimilarityDetector::class);
        $ctx = ConversationContext::fromConversation(
            app(ConversationHeaderParser::class)->parse($rawTwo, new HeaderContext(CarbonImmutable::now('UTC'), ['Teknisi'])),
            CarbonImmutable::now('UTC'),
        );

        $outside = $detector->detect([
            'jenis' => 'pengeluaran',
            'amount' => 250000,
            'category' => 'sparepart',
            'tanggal_wib' => '2026-12-26',
            'item_name' => 'sensor',
        ], [], $ctx);
        $this->assertNull($outside);

        $inside = $detector->detect([
            'jenis' => 'pengeluaran',
            'amount' => 250000,
            'category' => 'sparepart',
            'tanggal_wib' => '2026-12-25',
            'item_name' => 'sensor',
        ], [], $ctx);
        $this->assertNotNull($inside);
        $this->assertSame('K6', $inside->kind);
        $this->assertSame(1, $inside->proposed['window_days'] ?? null);
    }

    private function runCallback(string $data, int $messageId = 600): void
    {
        $callback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => $messageId,
            'callback_data' => $data,
            'callback_query_id' => 'cbq-'.$messageId.'-'.md5($data),
            'raw_text' => null,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        (new ProcessCallbackQuery($callback->id))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );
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
    private function scheduleEntry(array $overrides = []): array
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
    private function expenseEntry(array $overrides = []): array
    {
        return $this->aiEntry('pengeluaran', $overrides);
    }
}
