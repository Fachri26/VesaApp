<?php

namespace Tests\Feature\Replay;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Models\ConflictCase;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Settings\Settings;
use App\Services\Telegram\ConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReplayCallbackTest extends TestCase
{
    use RefreshDatabase;
    use ReplayTestHelpers;

    private const RAW_SCHEDULE = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';

    private const RAW_EXPENSE = '[12/24, 10:00] Teknisi: Bu X bayar transport 250rb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareReplayEnvironment();
    }

    protected function tearDown(): void
    {
        $this->unfreeze();
        parent::tearDown();
    }

    public function test_schedule_bot_replay_callback_previews_then_confirms_apply(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $changed = $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]);
        $this->bindAi([self::RAW_SCHEDULE => $changed]);

        $previewCallback = $this->runCallback("j:{$schedule->id}:replay:1", 600, 1001);

        $this->assertSame(
            'Perbandingan proses ulang dikirim. Konfirmasi untuk menerapkan.',
            $this->answerText((int) $previewCallback->id),
        );
        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);
        $this->assertSame(1001, (int) $confirmation->telegram_id);
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString("Proses ulang {$schedule->code}", $question['text']);
        $this->assertStringContainsString('25/12/2026 10:00 WIB', $question['text']);
        $this->assertStringContainsString('25/12/2026 11:00 WIB', $question['text']);
        $this->assertSame(
            ["c:{$confirmation->id}:ya", "c:{$confirmation->id}:batal"],
            array_column($question['buttons'][0], 'callback_data'),
        );
        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame('2026-12-25 03:00:00', $schedule->fresh()->starts_at?->utc()->format('Y-m-d H:i:s'));

        $confirmCallback = $this->runCallback("c:{$confirmation->id}:ya", 601, 1001);

        $this->assertSame('Konfirmasi disimpan.', $this->answerText((int) $confirmCallback->id));
        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertSame(
            "Jadwal {$schedule->code} diperbarui (versi 2).",
            $this->outboundPayload("confirm:{$confirmation->id}:edit")['text'],
        );

        $applied = $schedule->fresh();
        $this->assertSame(2, $applied->version);
        $this->assertSame('2026-12-25 04:00:00', $applied->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Schedule::query()->count());

        $audit = DB::table('audit_logs')
            ->where('action', 'schedule.updated')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('1001', $audit->actor);

        $latestVersion = DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('version', 2)
            ->sole();
        $this->assertSame('replay', $latestVersion->source);
        $this->assertSame((int) $confirmation->parse_result_id, (int) $latestVersion->parse_result_id);
    }

    public function test_stale_schedule_callback_version_returns_stale_without_preview(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $callback = $this->runCallback("j:{$schedule->id}:replay:2", 600, 1001);

        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText((int) $callback->id));
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $this->assertSame(1, $schedule->fresh()->version);
    }

    public function test_bot_type_change_preview_only_accepts_create_new(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([
            self::RAW_SCHEDULE => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => '100rb', 'bubble_index' => 0],
                'kategori' => 'transport',
                'status_bayar' => 'sudah',
            ]),
        ]);

        $previewCallback = $this->runCallback("j:{$schedule->id}:replay:1", 600, 1001);

        $this->assertSame(
            'Perbandingan perubahan jenis entri dikirim. Pilih buat entri baru atau batalkan.',
            $this->answerText((int) $previewCallback->id),
        );
        $confirmation = DB::table('pending_confirmations')->sole();
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString('Jenis entri berubah', $question['text']);
        $this->assertSame(
            ["c:{$confirmation->id}:pilih:baru", "c:{$confirmation->id}:batal"],
            array_column($question['buttons'][0], 'callback_data'),
        );

        $wrongCallback = $this->runCallback("c:{$confirmation->id}:ya", 601, 1001);

        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText((int) $wrongCallback->id));
        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(1, $schedule->fresh()->version);

        $createCallback = $this->runCallback("c:{$confirmation->id}:pilih:baru", 602, 1001);

        $this->assertSame('Konfirmasi disimpan.', $this->answerText((int) $createCallback->id));
        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $expense = Expense::query()->sole();
        $this->assertSame(100_000, $expense->amount);
        $this->assertSame(1, $expense->version);
        $this->assertSame(
            "Pengeluaran baru {$expense->code} dibuat.",
            $this->outboundPayload("confirm:{$confirmation->id}:edit")['text'],
        );
        $oldSchedule = $schedule->fresh();
        $this->assertSame(1, $oldSchedule->version);
        $this->assertSame('2026-12-25 03:00:00', $oldSchedule->starts_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_expense_bot_replay_callback_cancel_discards_preview(): void
    {
        $client = $this->client('Bu X');
        $initial = [
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            'kategori' => 'transport',
            'status_bayar' => 'sudah',
        ];
        [$expense] = $this->createExpenseViaMessage(self::RAW_EXPENSE, $this->expenseEntry($initial));
        $this->assertSame((int) $client->id, (int) $expense->client_id);
        $this->bindAi([
            self::RAW_EXPENSE => $this->expenseEntry(array_replace_recursive($initial, [
                'nominal' => ['teks' => '300rb'],
            ])),
        ]);

        $previewCallback = $this->runCallback("p:{$expense->id}:replay:1", 600, 1001);

        $this->assertSame(
            'Perbandingan proses ulang dikirim. Konfirmasi untuk menerapkan.',
            $this->answerText((int) $previewCallback->id),
        );
        $confirmation = DB::table('pending_confirmations')->sole();
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString("Proses ulang {$expense->code}", $question['text']);
        $this->assertStringContainsString('Rp 250.000', $question['text']);
        $this->assertStringContainsString('Rp 300.000', $question['text']);

        $cancelCallback = $this->runCallback("c:{$confirmation->id}:batal", 601, 1001);

        $this->assertSame('Jawaban diterima.', $this->answerText((int) $cancelCallback->id));
        $this->assertSame('ditolak', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertSame(
            'Proses ulang dibatalkan. Tidak ada perubahan.',
            $this->outboundPayload("confirm:{$confirmation->id}:edit")['text'],
        );
        $fresh = $expense->fresh();
        $this->assertSame(250_000, $fresh->amount);
        $this->assertSame(1, $fresh->version);
        $meta = $this->parseResultMeta((int) $confirmation->parse_result_id);
        $this->assertNotEmpty($meta['cancelled_at'] ?? null);
        $this->assertEmpty($meta['applied_at'] ?? null);
    }

    public function test_bot_replay_callback_no_change_and_ai_unavailable_do_not_open_confirmation(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);

        $noChange = $this->runCallback("j:{$schedule->id}:replay:1", 600, 1001);

        $this->assertSame('tidak ada perubahan.', $this->answerText((int) $noChange->id));
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $this->assertSame(2, DB::table('parse_results')->count());
        $latestParseId = (int) DB::table('parse_results')->max('id');
        $this->assertNotEmpty($this->parseResultMeta($latestParseId)['cancelled_at'] ?? null);
        $this->assertSame(1, $schedule->fresh()->version);

        $this->bindUnavailableAi();
        $unavailable = $this->runCallback("j:{$schedule->id}:replay:1", 601, 1001);

        $this->assertSame('AI sedang tidak tersedia; tidak ada perubahan.', $this->answerText((int) $unavailable->id));
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);
    }

    public function test_bot_replay_callback_on_manual_edited_entry_returns_k2_message(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        app(EntryWriter::class)->update(
            $schedule->fresh(),
            (int) $schedule->fresh()->version,
            ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual'],
            'admin@contoh.test',
            'admin',
        );
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry([
                'waktu' => ['teks' => 'jam 11', 'bubble_index' => 0],
                'masalah' => 'masalah baru',
                'lokasi' => 'Jl. Baru 2',
            ]),
        ]);

        $callback = $this->runCallback("j:{$schedule->id}:replay:2", 600, 1001);

        $this->assertSame(
            'Entri lama sudah diedit admin. Kasus K2 dibuka untuk ditinjau tanpa menimpa entri lama.',
            $this->answerText((int) $callback->id),
        );
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K2, $case->kind);
        $this->assertNull($case->resolved_at);
        $this->assertSame(2, $schedule->fresh()->version);
        $this->assertSame('Jl. Manual 9', $schedule->fresh()->location);
        $this->assertSame('masalah manual', $schedule->fresh()->problem);
    }

    public function test_bot_replay_callback_on_referenced_entry_is_blocked(): void
    {
        $client = $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ]);
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $callback = $this->runCallback("j:{$schedule->id}:replay:1", 600, 1001);

        $this->assertSame(
            'entri dirujuk dokumen final; proses ulang hanya lewat persetujuan admin di web',
            $this->answerText((int) $callback->id),
        );
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $this->assertSame(1, $schedule->fresh()->version);
    }

    public function test_k7_option_b_duplicate_paste_opens_replay_preview_and_applies_after_confirm(): void
    {
        Settings::set('conflict.K7', 'B', 'admin@contoh.test');
        $this->client('Bu X');
        $hash = $this->hashFor(self::RAW_SCHEDULE);
        [$schedule, $first] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry(), 101, $hash);
        $this->assertSame('selesai', $first->fresh()->status->value);

        $this->freezeAt('2026-12-24 11:00:00');
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);
        $second = $this->incoming([
            'raw_text' => self::RAW_SCHEDULE,
            'content_hash' => $hash,
            'message_id' => 102,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame('selesai', $second->fresh()->status->value);
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertNull(
            DB::table('outbound_messages')->where('idempotency_key', "entry:{$second->update_id}:reply")->first(),
        );

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K7, $case->kind);
        $this->assertSame('B', $case->chosen_option);
        $this->assertNotNull($case->resolved_at);
        $this->assertSame(1001, $case->resolved_by_telegram_id);
        $this->assertNull($case->resolved_by);
        $this->assertTrue($case->proposed['replay_handled'] ?? false);
        $this->assertSame('pratinjau', $case->proposed['result_action'] ?? null);
        $this->assertNotEmpty($case->proposed['replay_parse_result_id'] ?? null);

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);
        $this->assertSame((int) $case->proposed['replay_parse_result_id'], (int) $confirmation->parse_result_id);
        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString("Proses ulang {$schedule->code}", $question['text']);
        $this->assertStringContainsString('25/12/2026 11:00 WIB', $question['text']);

        $this->runCallback("c:{$confirmation->id}:ya", 601, 1001);

        $applied = $schedule->fresh();
        $this->assertSame(2, $applied->version);
        $this->assertSame('2026-12-25 04:00:00', $applied->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Schedule::query()->count());
    }

    public function test_k7_option_b_no_change_sends_plain_reply_and_resolves_case(): void
    {
        Settings::set('conflict.K7', 'B', 'admin@contoh.test');
        $this->client('Bu X');
        $hash = $this->hashFor(self::RAW_SCHEDULE);
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry(), 111, $hash);

        $this->freezeAt('2026-12-24 11:00:00');
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);
        $second = $this->incoming([
            'raw_text' => self::RAW_SCHEDULE,
            'content_hash' => $hash,
            'message_id' => 112,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertSame(
            "Sudah tercatat sebagai {$schedule->code}. Proses ulang: tidak ada perubahan.",
            $reply['text'],
        );
        $this->assertSame(0, DB::table('pending_confirmations')->count());
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(2, DB::table('parse_results')->count());

        $case = ConflictCase::query()->sole();
        $this->assertSame(ConflictKind::K7, $case->kind);
        $this->assertSame('B', $case->chosen_option);
        $this->assertTrue($case->proposed['replay_handled'] ?? false);
        $this->assertSame('tidak_ada_perubahan', $case->proposed['result_action'] ?? null);
    }

    public function test_k7_option_b_manual_edited_entry_opens_k2_and_resolves_k7_as_k2(): void
    {
        Settings::set('conflict.K7', 'B', 'admin@contoh.test');
        $this->client('Bu X');
        $hash = $this->hashFor(self::RAW_SCHEDULE);
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry(), 121, $hash);
        app(EntryWriter::class)->update(
            $schedule->fresh(),
            (int) $schedule->fresh()->version,
            ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual'],
            'admin@contoh.test',
            'admin',
        );
        $this->assertSame(2, $schedule->fresh()->version);

        $this->freezeAt('2026-12-24 11:00:00');
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry([
                'waktu' => ['teks' => 'jam 11', 'bubble_index' => 0],
                'masalah' => 'masalah baru',
                'lokasi' => 'Jl. Baru 2',
            ]),
        ]);
        $second = $this->incoming([
            'raw_text' => self::RAW_SCHEDULE,
            'content_hash' => $hash,
            'message_id' => 122,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $reply = $this->outboundPayload("entry:{$second->update_id}:reply");
        $this->assertStringContainsString('Kasus K2 dibuka', $reply['text']);
        $this->assertSame(0, DB::table('pending_confirmations')->count());

        $k7 = ConflictCase::query()->where('kind', ConflictKind::K7->value)->sole();
        $this->assertSame('B', $k7->chosen_option);
        $this->assertTrue($k7->proposed['replay_handled'] ?? false);
        $this->assertSame('k2', $k7->proposed['result_action'] ?? null);
        $k2Id = (int) ($k7->proposed['conflict_case_id'] ?? 0);
        $this->assertGreaterThan(0, $k2Id);

        $k2 = ConflictCase::query()->findOrFail($k2Id);
        $this->assertSame(ConflictKind::K2, $k2->kind);
        $this->assertNull($k2->resolved_at);
        $this->assertSame((int) $schedule->id, (int) $k2->entry_id);
        $this->assertSame(EntryType::Schedule, $k2->entry_type);

        $fresh = $schedule->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame('Jl. Manual 9', $fresh->location);
        $this->assertSame('masalah manual', $fresh->problem);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
    }
}
