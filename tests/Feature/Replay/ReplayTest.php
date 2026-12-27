<?php

namespace Tests\Feature\Replay;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Models\ConflictCase;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Parser\Ai\AiInvalidOutputException;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\AiParseResult;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Decision\Decision;
use App\Services\Replay\ReplayPreview;
use App\Services\Replay\ReplayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class ReplayTest extends TestCase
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

    public function test_schedule_replay_preview_then_apply_writes_one_new_version_and_parse_result_without_changing_row_count(): void
    {
        $this->client('Bu X');
        [$schedule, $message] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $originalParseResultId = (int) $schedule->parse_result_id;
        $this->assertSame(1, $schedule->version);
        $this->assertSame(1, DB::table('parse_results')->count());

        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );

        $this->assertSame((int) $schedule->id, $preview->entryId);
        $this->assertSame(EntryType::Schedule, $preview->entryType);
        $this->assertSame(1, $preview->entryVersion);
        $this->assertFalse($preview->typeChanged);
        $this->assertNull($preview->conflictCaseId);
        $this->assertSame((int) $message->id, $preview->pesanMasukId);
        $this->assertArrayHasKey('starts_at', $preview->diff->toArray());
        $this->assertSame('25/12/2026 10:00 WIB', $preview->diff['starts_at']['old']);
        $this->assertSame('25/12/2026 11:00 WIB', $preview->diff['starts_at']['new']);

        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertSame(1, Schedule::query()->count());
        $unchanged = $schedule->fresh();
        $this->assertSame(1, $unchanged->version);
        $this->assertSame('2026-12-25 03:00:00', $unchanged->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test');

        $this->assertSame('updated', $result['action']);
        $this->assertSame('schedule', $result['entry_type']);
        $this->assertSame((int) $schedule->id, $result['entry_id']);
        $this->assertSame($schedule->code, $result['entry_code']);
        $this->assertSame(2, $result['version']);
        $this->assertSame('Proses ulang diterapkan.', $result['message']);

        $applied = $schedule->fresh();
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(2, $applied->version);
        $this->assertSame('2026-12-25 04:00:00', $applied->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame($originalParseResultId, (int) $applied->parse_result_id);

        $latestVersion = DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('version', 2)
            ->first();
        $this->assertNotNull($latestVersion);
        $this->assertSame('replay', $latestVersion->source);
        $this->assertSame($preview->parseResultId, (int) $latestVersion->parse_result_id);
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $audit = DB::table('audit_logs')
            ->where('action', 'schedule.updated')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('starts_at', $changes);
        $this->assertSame('2026-12-25T03:00:00.000000Z', $changes['starts_at']['from']);
        $this->assertSame('2026-12-25T04:00:00.000000Z', $changes['starts_at']['to']);

        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertNotEmpty($meta['applied_at'] ?? null);
        $this->assertSame('updated', $meta['applied_result']['action'] ?? null);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'pratinjau proses ulang sudah diterapkan',
        );
        $this->assertSame(2, $schedule->fresh()->version);
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
    }

    public function test_no_change_replay_does_not_create_a_new_version(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());

        $preview = $this->previewSchedule($schedule, self::RAW_SCHEDULE, $this->scheduleEntry());

        $this->assertTrue($preview->diff->isEmpty());
        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test');

        $this->assertSame('no_change', $result['action']);
        $this->assertSame(1, $result['version']);
        $this->assertSame('tidak ada perubahan', $result['message']);
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'schedule.updated')->where('entry_id', $schedule->id)->count());
        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertSame('no_change', $meta['applied_result']['action'] ?? null);
    }

    public function test_expense_replay_preview_and_apply_updates_amount_with_replay_version_and_audit(): void
    {
        $client = $this->client('Bu X');
        $initial = [
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            'kategori' => 'transport',
            'status_bayar' => 'sudah',
        ];
        [$expense] = $this->createExpenseViaMessage(self::RAW_EXPENSE, $this->expenseEntry($initial));
        $this->assertSame(250_000, $expense->amount);
        $this->assertSame(1, $expense->version);
        $this->assertSame((int) $client->id, (int) $expense->client_id);

        $this->bindAi([
            self::RAW_EXPENSE => $this->expenseEntry(array_replace_recursive($initial, [
                'nominal' => ['teks' => '300rb'],
            ])),
        ]);
        $preview = app(ReplayService::class)->preview(EntryType::Expense, (int) $expense->id, 'admin@contoh.test');

        $this->assertSame(EntryType::Expense, $preview->entryType);
        $this->assertArrayHasKey('amount', $preview->diff->toArray());
        $this->assertSame('Rp 250.000', $preview->diff['amount']['old']);
        $this->assertSame('Rp 300.000', $preview->diff['amount']['new']);
        $this->assertSame(250_000, $expense->fresh()->amount);
        $this->assertSame(1, $expense->fresh()->version);

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test');

        $this->assertSame('updated', $result['action']);
        $this->assertSame('expense', $result['entry_type']);
        $this->assertSame(2, $result['version']);
        $updated = $expense->fresh();
        $this->assertSame(300_000, $updated->amount);
        $this->assertSame(2, $updated->version);
        $this->assertSame(1, Expense::query()->count());

        $version = DB::table('entry_versions')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->where('version', 2)
            ->first();
        $this->assertNotNull($version);
        $this->assertSame('replay', $version->source);
        $this->assertSame($preview->parseResultId, (int) $version->parse_result_id);

        $audit = DB::table('audit_logs')
            ->where('action', 'expense.updated')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(250_000, $changes['amount']['from']);
        $this->assertSame(300_000, $changes['amount']['to']);
    }

    public function test_replay_unavailable_when_raw_text_missing_or_message_skipped(): void
    {
        $this->client('Bu X');
        [$schedule, $message] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );

        DB::table('pesan_masuk')->where('id', $message->id)->update(['raw_text' => null]);

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
            'pesan asli sudah dihapus; ubah manual',
        );

        DB::table('pesan_masuk')->where('id', $message->id)->update([
            'raw_text' => self::RAW_SCHEDULE,
            'status' => 'dilewati',
        ]);

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
            'pesan asli sudah dihapus; ubah manual',
        );
    }

    public function test_manual_edited_schedule_opens_k2_and_option_a_keeps_entry_unchanged(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $schedule = $this->manualEdit($schedule, ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual']);
        $this->assertSame(2, $schedule->version);

        $preview = $this->previewSchedule($schedule, self::RAW_SCHEDULE, $this->changedScheduleEntry());

        $this->assertNotNull($preview->conflictCaseId);
        $case = ConflictCase::query()->findOrFail($preview->conflictCaseId);
        $this->assertSame(ConflictKind::K2, $case->kind);
        $this->assertNull($case->resolved_at);
        $this->assertSame((int) $schedule->id, (int) $case->entry_id);
        $manual = $case->proposed['manually_edited_columns'] ?? [];
        sort($manual);
        $this->assertSame(['location', 'problem'], $manual);

        $unchanged = $schedule->fresh();
        $this->assertSame(2, $unchanged->version);
        $this->assertSame('Jl. Manual 9', $unchanged->location);
        $this->assertSame('masalah manual', $unchanged->problem);
        $this->assertSame('2026-12-25 03:00:00', $unchanged->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
            'masih ada proses ulang tertunda',
        );

        $resolved = app(ConflictCaseService::class)->resolve((int) $case->id, 'A', 'admin@contoh.test');

        $this->assertSame('A', $resolved->chosen_option);
        $this->assertSame('tampilkan', $resolved->proposed['result_action'] ?? null);
        $this->assertNotNull($resolved->resolved_at);
        $still = $schedule->fresh();
        $this->assertSame(2, $still->version);
        $this->assertSame('Jl. Manual 9', $still->location);
        $this->assertSame('masalah manual', $still->problem);
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_resolved')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
    }

    public function test_k2_option_b_keeps_manual_entry_and_marks_replay_cancelled(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $schedule = $this->manualEdit($schedule, ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual']);
        $preview = $this->previewSchedule($schedule, self::RAW_SCHEDULE, $this->changedScheduleEntry());
        $caseId = (int) $preview->conflictCaseId;

        $resolved = app(ConflictCaseService::class)->resolve($caseId, 'B', 'admin@contoh.test');

        $this->assertSame('B', $resolved->chosen_option);
        $this->assertSame('pertahankan_manual', $resolved->proposed['result_action'] ?? null);
        $fresh = $schedule->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame('Jl. Manual 9', $fresh->location);
        $this->assertSame('masalah manual', $fresh->problem);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'schedule.updated')->where('entry_id', $schedule->id)->count());

        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertNotEmpty($meta['cancelled_at'] ?? null);
        $this->assertEmpty($meta['applied_at'] ?? null);
    }

    public function test_k2_option_c_overwrites_entry_with_audit(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $schedule = $this->manualEdit($schedule, ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual']);
        $preview = $this->previewSchedule($schedule, self::RAW_SCHEDULE, $this->changedScheduleEntry());

        $resolved = app(ConflictCaseService::class)->resolve((int) $preview->conflictCaseId, 'C', 'admin@contoh.test');

        $this->assertSame('C', $resolved->chosen_option);
        $this->assertSame('timpa', $resolved->proposed['result_action'] ?? null);
        $this->assertSame(3, $resolved->proposed['result_version'] ?? null);

        $fresh = $schedule->fresh();
        $this->assertSame(3, $fresh->version);
        $this->assertSame('2026-12-25 04:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('Jl. Baru 2', $fresh->location);
        $this->assertSame('masalah baru', $fresh->problem);

        $version = DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('version', 3)
            ->first();
        $this->assertNotNull($version);
        $this->assertSame('replay', $version->source);
        $this->assertSame($preview->parseResultId, (int) $version->parse_result_id);

        $audit = DB::table('audit_logs')
            ->where('action', 'schedule.updated')
            ->where('entry_id', $schedule->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('starts_at', $changes);
        $this->assertArrayHasKey('location', $changes);
        $this->assertArrayHasKey('problem', $changes);

        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertNotEmpty($meta['applied_at'] ?? null);
        $this->assertSame('overwritten', $meta['applied_result']['action'] ?? null);
        $this->assertSame(3, $meta['applied_result']['version'] ?? null);
    }

    public function test_k2_option_d_only_updates_columns_not_manually_edited(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $schedule = $this->manualEdit($schedule, ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual']);
        $preview = $this->previewSchedule($schedule, self::RAW_SCHEDULE, $this->changedScheduleEntry());

        $resolved = app(ConflictCaseService::class)->resolve((int) $preview->conflictCaseId, 'D', 'admin@contoh.test');

        $this->assertSame('D', $resolved->chosen_option);
        $this->assertSame('gabung', $resolved->proposed['result_action'] ?? null);

        $fresh = $schedule->fresh();
        $this->assertSame(3, $fresh->version);
        $this->assertSame('2026-12-25 04:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('Jl. Manual 9', $fresh->location);
        $this->assertSame('masalah manual', $fresh->problem);

        $audit = DB::table('audit_logs')
            ->where('action', 'schedule.updated')
            ->where('entry_id', $schedule->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('starts_at', $changes);
        $this->assertArrayNotHasKey('location', $changes);
        $this->assertArrayNotHasKey('problem', $changes);

        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertSame('merged', $meta['applied_result']['action'] ?? null);
    }

    public function test_k2_resolution_rejects_stale_entry_version_and_rolls_back(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $schedule = $this->manualEdit($schedule, ['location' => 'Jl. Manual 9', 'problem' => 'masalah manual']);
        $preview = $this->previewSchedule($schedule, self::RAW_SCHEDULE, $this->changedScheduleEntry());
        $caseId = (int) $preview->conflictCaseId;

        $schedule = $this->manualEdit($schedule, ['problem' => 'edit kedua']);
        $this->assertSame(3, $schedule->version);

        $this->assertReplayThrows(
            InvalidArgumentException::class,
            fn () => app(ConflictCaseService::class)->resolve($caseId, 'C', 'admin@contoh.test'),
            'versi entri sudah berubah; ulangi pratinjau',
        );

        $case = ConflictCase::query()->findOrFail($caseId);
        $this->assertNull($case->resolved_at);
        $this->assertNull($case->chosen_option);
        $fresh = $schedule->fresh();
        $this->assertSame(3, $fresh->version);
        $this->assertSame('edit kedua', $fresh->problem);
        $this->assertSame('Jl. Manual 9', $fresh->location);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(3, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'conflict_resolved')->where('entry_id', $schedule->id)->count());
    }

    public function test_failed_message_clear_replay_creates_one_entry_and_marks_message_selesai_once(): void
    {
        $this->client('Bu X');
        $message = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 700]);
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);

        $preview = app(ReplayService::class)->replayFailedMessage((int) $message->id, 'admin@contoh.test');

        $this->assertInstanceOf(ReplayPreview::class, $preview);
        $this->assertNull($preview->entryId);
        $this->assertSame(EntryType::Schedule, $preview->entryType);
        $this->assertSame(0, $preview->entryVersion);
        $this->assertSame((int) $message->id, $preview->pesanMasukId);
        $this->assertFalse($preview->typeChanged);
        $this->assertNull($preview->conflictCaseId);
        $this->assertFalse($preview->diff->isEmpty());
        $this->assertSame(0, Schedule::query()->count());
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame('gagal', $message->fresh()->status->value);

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test');

        $this->assertSame('created', $result['action']);
        $this->assertSame('schedule', $result['entry_type']);
        $this->assertSame((int) $message->id, $result['message_id']);
        $this->assertSame('Entri baru dibuat.', $result['message']);
        $this->assertSame(1, $result['version']);
        $this->assertMatchesRegularExpression('/^J-\d+$/', (string) $result['entry_code']);

        $schedule = Schedule::query()->sole();
        $this->assertSame((int) $schedule->id, $result['entry_id']);
        $this->assertSame($result['entry_code'], $schedule->code);
        $this->assertSame($preview->parseResultId, (int) $schedule->parse_result_id);
        $this->assertSame('2026-12-25 03:00:00', $schedule->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $schedule->version);

        $version = DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->sole();
        $this->assertSame(1, (int) $version->version);
        $this->assertSame('replay', $version->source);
        $this->assertSame($preview->parseResultId, (int) $version->parse_result_id);

        $audit = DB::table('audit_logs')
            ->where('action', 'schedule.created')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->sole();
        $this->assertSame('admin@contoh.test', $audit->actor);

        $freshMessage = $message->fresh();
        $this->assertSame('selesai', $freshMessage->status->value);
        $this->assertNotNull($freshMessage->processed_at);
        $this->assertSame(3, (int) $freshMessage->attempts);
        $this->assertNull($freshMessage->last_error);
        $this->assertNull($freshMessage->lease_until);

        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertNotEmpty($meta['applied_at'] ?? null);
        $this->assertSame('created', $meta['applied_result']['action'] ?? null);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'pratinjau proses ulang sudah diterapkan',
        );
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, DB::table('parse_results')->count());
    }

    public function test_failed_message_replay_rejects_stale_status_and_non_failed_messages(): void
    {
        $this->client('Bu X');
        $message = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 701]);
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);
        $preview = app(ReplayService::class)->replayFailedMessage((int) $message->id, 'admin@contoh.test');
        $this->assertInstanceOf(ReplayPreview::class, $preview);

        DB::table('pesan_masuk')->where('id', $message->id)->update([
            'status' => 'selesai',
            'processed_at' => now('UTC'),
            'last_error' => null,
        ]);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'pesan sudah diproses; ulangi pratinjau',
        );
        $this->assertSame(0, Schedule::query()->count());
        $this->assertEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);

        $selesai = $this->incoming([
            'status' => 'selesai',
            'raw_text' => self::RAW_SCHEDULE,
            'content_hash' => $this->hashFor(self::RAW_SCHEDULE),
            'message_id' => 702,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->replayFailedMessage((int) $selesai->id, 'admin@contoh.test'),
            'hanya pesan berstatus gagal yang dapat diproses ulang',
        );

        $withoutRaw = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 703, 'raw_text' => null]);
        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->replayFailedMessage((int) $withoutRaw->id, 'admin@contoh.test'),
            'pesan asli sudah dihapus; ubah manual',
        );

        $skipped = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 704, 'status' => 'dilewati']);
        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->replayFailedMessage((int) $skipped->id, 'admin@contoh.test'),
            'pesan asli sudah dihapus; ubah manual',
        );
    }

    public function test_failed_message_ambiguous_replay_returns_decision_and_opens_confirmation(): void
    {
        $this->client('Bu X');
        $raw = '[12/24, 10:00] Teknisi: Bu X beli ram';
        $message = $this->failedMessage($raw, ['message_id' => 705]);
        $this->bindAi([
            $raw => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => null, 'bubble_index' => null],
                'kategori' => 'sparepart',
                'nama_barang' => 'ram',
            ]),
        ]);

        $result = app(ReplayService::class)->replayFailedMessage((int) $message->id, 'admin@contoh.test');

        $this->assertInstanceOf(Decision::class, $result);
        $this->assertSame(Decision::OUTCOME_TANYA, $result->outcome);
        $this->assertTrue($result->needsQuestion());
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(0, Schedule::query()->count());
        $this->assertSame(1, DB::table('parse_results')->count());

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);
        $this->assertSame(1001, (int) $confirmation->telegram_id);
        $this->assertSame((int) $message->id, (int) $confirmation->pesan_masuk_id);
        $parseResultId = (int) DB::table('parse_results')->value('id');
        $this->assertSame($parseResultId, (int) $confirmation->parse_result_id);

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString('Berapa nominalnya?', $question['text']);

        $fresh = $message->fresh();
        $this->assertSame('gagal', $fresh->status->value);
        $this->assertSame('header_tidak_valid', $fresh->last_error);
    }

    public function test_replay_ai_unavailable_and_invalid_output_do_not_change_entries(): void
    {
        $this->client('Bu X');
        [$schedule, $message] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->assertSame(1, DB::table('parse_results')->count());

        $this->bindUnavailableAi();
        $this->assertReplayThrows(
            AiUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
        );
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $this->app->instance(AiParser::class, new class implements AiParser
        {
            public function parse(AiParseRequest $request): AiParseResult
            {
                throw new AiInvalidOutputException(['rusak']);
            }
        });
        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
            'hasil proses ulang tidak valid; ubah manual',
        );
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);

        DB::table('pesan_masuk')->where('id', $message->id)->update([
            'raw_text' => '[12/24, 25:00] Teknisi: Bu X minta servis laptop besok jam 10',
        ]);
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);
        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
            'hasil proses ulang tidak valid; ubah manual',
        );
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);
    }

    public function test_failed_message_replay_ai_unavailable_invalid_output_and_invalid_header_update_failure_state(): void
    {
        $this->client('Bu X');

        $unavailable = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 710]);
        $this->bindUnavailableAi();
        $this->assertNull(app(ReplayService::class)->replayFailedMessage((int) $unavailable->id, 'admin@contoh.test'));
        $freshUnavailable = $unavailable->fresh();
        $this->assertSame('gagal', $freshUnavailable->status->value);
        $this->assertSame('ai_unavailable', $freshUnavailable->last_error);
        $this->assertSame(3, (int) $freshUnavailable->attempts);
        $this->assertSame(0, DB::table('parse_results')->count());
        $this->assertSame(0, Schedule::query()->count());

        $invalid = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 711]);
        $this->app->instance(AiParser::class, new class implements AiParser
        {
            public function parse(AiParseRequest $request): AiParseResult
            {
                throw new AiInvalidOutputException(['rusak']);
            }
        });
        $this->assertNull(app(ReplayService::class)->replayFailedMessage((int) $invalid->id, 'admin@contoh.test'));
        $freshInvalid = $invalid->fresh();
        $this->assertSame('gagal', $freshInvalid->status->value);
        $this->assertSame('invalid_output', $freshInvalid->last_error);
        $this->assertSame(0, DB::table('parse_results')->count());
        $this->assertSame(0, Schedule::query()->count());

        $rawInvalidHeader = '[12/24, 25:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $badHeader = $this->failedMessage($rawInvalidHeader, ['message_id' => 712]);
        $this->assertNull(app(ReplayService::class)->replayFailedMessage((int) $badHeader->id, 'admin@contoh.test'));
        $freshBadHeader = $badHeader->fresh();
        $this->assertSame('gagal', $freshBadHeader->status->value);
        $this->assertSame('header_tidak_valid', $freshBadHeader->last_error);
        $this->assertSame(0, DB::table('parse_results')->count());
        $this->assertSame(0, Schedule::query()->count());
    }

    public function test_preview_dto_is_minimal_and_round_trips(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );

        $payload = $preview->toArray();
        $this->assertSame([
            'entry_id',
            'entry_type',
            'entry_version',
            'parse_result_id',
            'payload_hash',
            'diff',
            'expires_at',
            'type_changed',
            'conflict_case_id',
            'pesan_masuk_id',
        ], array_keys($payload));

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('raw_text', $encoded);
        $this->assertStringNotContainsString('masked_text', $encoded);
        $this->assertStringNotContainsString(self::RAW_SCHEDULE, $encoded);
        $this->assertStringNotContainsString('Teknisi', $encoded);
        $this->assertStringNotContainsString('Bu X', $encoded);
        $this->assertStringNotContainsString('servis laptop', $encoded);
        $this->assertStringNotContainsString('KLIEN-DIKENAL-1', $encoded);

        $restored = ReplayPreview::tryFromArray($payload);
        $this->assertInstanceOf(ReplayPreview::class, $restored);
        $this->assertSame($preview->entryId, $restored->entryId);
        $this->assertSame($preview->entryType, $restored->entryType);
        $this->assertSame($preview->entryVersion, $restored->entryVersion);
        $this->assertSame($preview->parseResultId, $restored->parseResultId);
        $this->assertSame($preview->payloadHash, $restored->payloadHash);
        $this->assertSame($preview->expiresAt->toIso8601String(), $restored->expiresAt->toIso8601String());
        $this->assertSame($preview->typeChanged, $restored->typeChanged);
        $this->assertSame($preview->conflictCaseId, $restored->conflictCaseId);
        $this->assertSame($preview->pesanMasukId, $restored->pesanMasukId);
        $this->assertSame($preview->diff->toArray(), $restored->diff->toArray());
    }

    public function test_concurrent_entry_replay_is_rejected_until_discarded(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $service = app(ReplayService::class);

        $first = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );
        $this->assertSame(2, DB::table('parse_results')->count());

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test'),
            'masih ada proses ulang tertunda',
        );
        $this->assertSame(2, DB::table('parse_results')->count());

        app(ReplayService::class)->discard($first);
        $second = app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test');
        $this->assertNotSame($first->parseResultId, $second->parseResultId);
        $this->assertSame(3, DB::table('parse_results')->count());

        app(ReplayService::class)->discard($second);
    }

    public function test_concurrent_failed_message_replay_is_rejected_until_discarded(): void
    {
        $this->client('Bu X');
        $message = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 720]);
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);

        $first = app(ReplayService::class)->replayFailedMessage((int) $message->id, 'admin@contoh.test');
        $this->assertInstanceOf(ReplayPreview::class, $first);
        $this->assertSame(1, DB::table('parse_results')->count());

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->replayFailedMessage((int) $message->id, 'admin@contoh.test'),
            'masih ada proses ulang tertunda',
        );
        $this->assertSame(1, DB::table('parse_results')->count());

        app(ReplayService::class)->discard($first);
        $this->assertNotEmpty($this->parseResultMeta($first->parseResultId)['cancelled_at'] ?? null);

        $second = app(ReplayService::class)->replayFailedMessage((int) $message->id, 'admin@contoh.test');
        $this->assertInstanceOf(ReplayPreview::class, $second);
        $this->assertNotSame($first->parseResultId, $second->parseResultId);
        $this->assertSame(2, DB::table('parse_results')->count());
    }

    public function test_expired_preview_is_rejected_without_change(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );

        $this->freezeAt('2026-12-24 10:31:00');

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'pratinjau proses ulang kedaluwarsa; ulangi pratinjau',
        );

        $fresh = $schedule->fresh();
        $this->assertSame(1, $fresh->version);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);
    }

    public function test_tampered_preview_payload_hash_is_rejected_without_change(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );

        $tampered = ReplayPreview::tryFromArray(array_merge($preview->toArray(), [
            'payload_hash' => str_repeat('a', 64),
        ]));
        $this->assertInstanceOf(ReplayPreview::class, $tampered);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($tampered, 'admin@contoh.test'),
            'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau',
        );

        $fresh = $schedule->fresh();
        $this->assertSame(1, $fresh->version);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);
    }

    public function test_stale_entry_version_after_other_edit_is_rejected_without_change(): void
    {
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        );

        $schedule = $this->manualEdit($schedule, ['problem' => 'edit lain']);
        $this->assertSame(2, $schedule->version);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'versi entri sudah berubah; ulangi pratinjau',
        );

        $fresh = $schedule->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame('edit lain', $fresh->problem);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'schedule.updated')->where('entry_id', $schedule->id)->count());
        $this->assertEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);
    }

    public function test_referenced_entry_blocks_bot_actor_but_allows_admin_web_and_keeps_document_unchanged(): void
    {
        $client = $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $document = Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ]);
        $before = DB::table('documents')->where('id', $document->id)->first();
        $this->assertNotNull($before);

        $changed = $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]);
        $this->bindAi([self::RAW_SCHEDULE => $changed]);

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, '1001'),
            'entri dirujuk dokumen final; proses ulang hanya lewat persetujuan admin di web',
        );
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);

        $preview = app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, 'admin@contoh.test');
        $this->assertSame(2, DB::table('parse_results')->count());

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->apply($preview, '1001'),
            'entri dirujuk dokumen final; proses ulang hanya lewat persetujuan admin di web',
        );
        $this->assertSame(1, $schedule->fresh()->version);

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test');
        $this->assertSame('updated', $result['action']);
        $this->assertSame(2, $result['version']);
        $this->assertSame('2026-12-25 04:00:00', $schedule->fresh()->starts_at?->utc()->format('Y-m-d H:i:s'));

        $after = DB::table('documents')->where('id', $document->id)->first();
        $this->assertSame($before->status, $after->status);
        $this->assertSame($before->number, $after->number);
        $this->assertSame($before->schedule_id, $after->schedule_id);
        $this->assertSame($before->updated_at, $after->updated_at);
        $this->assertSame(1, DB::table('documents')->count());
    }

    public function test_type_change_requires_confirmation_and_creates_new_entry_without_touching_old_entry(): void
    {
        $client = $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());

        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => '100rb', 'bubble_index' => 0],
                'kategori' => 'transport',
                'status_bayar' => 'sudah',
            ]),
        );

        $this->assertTrue($preview->typeChanged);
        $this->assertNull($preview->conflictCaseId);
        $this->assertSame(EntryType::Schedule, $preview->entryType);
        $this->assertSame((int) $schedule->id, $preview->entryId);
        $this->assertSame(1, $preview->entryVersion);
        $diff = $preview->diff->toArray();
        $this->assertArrayHasKey('old_starts_at', $diff);
        $this->assertSame('25/12/2026 10:00 WIB', $diff['old_starts_at']['old']);
        $this->assertSame('-', $diff['old_starts_at']['new']);
        $this->assertArrayHasKey('new_amount', $diff);
        $this->assertSame('-', $diff['new_amount']['old']);
        $this->assertSame('Rp 100.000', $diff['new_amount']['new']);
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(2, DB::table('parse_results')->count());

        $this->assertReplayThrows(
            ReplayUnavailableException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'jenis entri berubah; pilih buat entri baru atau batalkan',
        );
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(1, $schedule->fresh()->version);

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test', true);

        $this->assertSame('created', $result['action']);
        $this->assertSame('expense', $result['entry_type']);
        $this->assertTrue($result['type_changed']);
        $this->assertSame('Entri baru dibuat.', $result['message']);
        $this->assertSame(1, $result['version']);
        $this->assertMatchesRegularExpression('/^P-\d+$/', (string) $result['entry_code']);

        $expense = Expense::query()->sole();
        $this->assertSame((int) $expense->id, $result['entry_id']);
        $this->assertSame(100_000, $expense->amount);
        $this->assertSame('transport', $expense->category?->name);
        $this->assertSame((int) $client->id, (int) $expense->client_id);
        $this->assertSame(1, $expense->version);
        $this->assertSame($preview->parseResultId, (int) $expense->parse_result_id);
        $this->assertSame('sudah_dibayar', $expense->status->value);

        $oldSchedule = $schedule->fresh();
        $this->assertSame(1, $oldSchedule->version);
        $this->assertSame('2026-12-25 03:00:00', $oldSchedule->starts_at?->utc()->format('Y-m-d H:i:s'));

        $version = DB::table('entry_versions')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->sole();
        $this->assertSame(1, (int) $version->version);
        $this->assertSame('replay', $version->source);
        $this->assertSame($preview->parseResultId, (int) $version->parse_result_id);

        $audit = DB::table('audit_logs')
            ->where('action', 'expense.created')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->sole();
        $this->assertSame('admin@contoh.test', $audit->actor);

        $meta = $this->parseResultMeta($preview->parseResultId);
        $this->assertNotEmpty($meta['applied_at'] ?? null);
        $this->assertTrue($meta['applied_result']['type_changed'] ?? false);
        $this->assertSame('created', $meta['applied_result']['action'] ?? null);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test', true),
            'pratinjau proses ulang sudah diterapkan',
        );
        $this->assertSame(1, Expense::query()->count());
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function manualEdit(Schedule $schedule, array $changes): Schedule
    {
        $updated = app(EntryWriter::class)->update(
            $schedule->fresh(),
            (int) $schedule->fresh()->version,
            $changes,
            'admin@contoh.test',
            'admin',
        );

        return $updated->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function changedScheduleEntry(): array
    {
        return $this->scheduleEntry([
            'waktu' => ['teks' => 'jam 11', 'bubble_index' => 0],
            'masalah' => 'masalah baru',
            'lokasi' => 'Jl. Baru 2',
        ]);
    }
}
