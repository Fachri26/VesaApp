<?php

namespace Tests\Feature\Replay;

use App\Enums\ConflictKind;
use App\Models\ConflictCase;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Audit\EntryWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReplayWebTest extends TestCase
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

    public function test_non_admin_is_forbidden_on_preview_apply_and_failed_message_replay(): void
    {
        config(['auth.admin.developer_allowed_in_testing' => false]);
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'dev@contoh.test',
            'role' => 'developer',
        ]);
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $failed = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 700]);

        $this->actingAs($developer)->post(route('replays.store', ['schedule', $schedule->id]))->assertForbidden();
        $this->actingAs($developer)->post(route('replays.apply'))->assertForbidden();
        $this->actingAs($developer)->post(route('replays.store-failed', ['messageId' => $failed->id]))->assertForbidden();

        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame('gagal', $failed->fresh()->status->value);
    }

    public function test_admin_previews_and_applies_schedule_replay_via_web_with_safe_session_payload(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $previewResponse = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));

        $previewResponse->assertRedirect();
        $previewResponse->assertSessionHas('status', 'Pratinjau proses ulang siap dikonfirmasi.');
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);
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
        $this->assertSame((int) $schedule->id, $payload['entry_id']);
        $this->assertSame('schedule', $payload['entry_type']);
        $this->assertSame(1, $payload['entry_version']);
        $this->assertFalse($payload['type_changed']);
        $this->assertNull($payload['conflict_case_id']);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('raw_text', $encoded);
        $this->assertStringNotContainsString('masked_text', $encoded);
        $this->assertStringNotContainsString(self::RAW_SCHEDULE, $encoded);
        $this->assertStringNotContainsString('Teknisi', $encoded);
        $this->assertStringNotContainsString('Bu X', $encoded);
        $this->assertStringNotContainsString('servis laptop', $encoded);
        $this->assertStringNotContainsString('KLIEN-DIKENAL-1', $encoded);
        $previewResponse->assertSessionHas('replay.preview', $payload);

        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame('2026-12-25 03:00:00', $schedule->fresh()->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $applyResponse = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
            'confirm_type_change' => false,
        ]);

        $applyResponse->assertRedirect();
        $applyResponse->assertSessionHas('status', 'Proses ulang diterapkan.');
        $applyResponse->assertSessionHas('replay_result', function (mixed $result) use ($schedule): bool {
            return is_array($result)
                && ($result['action'] ?? null) === 'updated'
                && ($result['entry_type'] ?? null) === 'schedule'
                && (int) ($result['entry_id'] ?? 0) === (int) $schedule->id
                && ($result['entry_code'] ?? null) === $schedule->code
                && (int) ($result['version'] ?? 0) === 2;
        });
        $applyResponse->assertSessionMissing('replay.preview');

        $applied = $schedule->fresh();
        $this->assertSame(2, $applied->version);
        $this->assertSame('2026-12-25 04:00:00', $applied->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->where('version', 2)->count());
        $audit = DB::table('audit_logs')
            ->where('action', 'schedule.updated')
            ->where('entry_id', $schedule->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $meta = $this->parseResultMeta((int) $payload['parse_result_id']);
        $this->assertNotEmpty($meta['applied_at'] ?? null);
        $this->assertSame('updated', $meta['applied_result']['action'] ?? null);

        $again = $this->actingAs($admin)->post(route('replays.apply'));
        $again->assertRedirect();
        $again->assertSessionHas('error', 'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau');
        $this->assertSame(2, $schedule->fresh()->version);
    }

    public function test_admin_can_cancel_preview_and_mismatched_parse_result_id_is_rejected(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $previewResponse = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);

        $mismatch = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => (int) $payload['parse_result_id'] + 999,
        ]);
        $mismatch->assertRedirect();
        $mismatch->assertSessionHas('error', 'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau');
        $mismatch->assertSessionHas('replay.preview', $payload);
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertEmpty($this->parseResultMeta((int) $payload['parse_result_id'])['applied_at'] ?? null);

        $cancel = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
            'cancel' => true,
        ]);

        $cancel->assertRedirect();
        $cancel->assertSessionHas('status', 'Proses ulang dibatalkan. Tidak ada perubahan.');
        $cancel->assertSessionMissing('replay.preview');
        $fresh = $schedule->fresh();
        $this->assertSame(1, $fresh->version);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $meta = $this->parseResultMeta((int) $payload['parse_result_id']);
        $this->assertNotEmpty($meta['cancelled_at'] ?? null);
        $this->assertEmpty($meta['applied_at'] ?? null);
    }

    public function test_admin_preview_no_change_and_manual_edited_k2_case_via_web(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);

        $noChange = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));

        $noChange->assertRedirect();
        $noChange->assertSessionHas('status', 'tidak ada perubahan.');
        $noChange->assertSessionMissing('replay.preview');
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(2, DB::table('parse_results')->count());
        $latestParseId = (int) DB::table('parse_results')->max('id');
        $this->assertNotEmpty($this->parseResultMeta($latestParseId)['cancelled_at'] ?? null);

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

        $k2 = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));

        $k2->assertRedirect();
        $k2->assertSessionHas(
            'status',
            'Entri lama sudah diedit admin. Kasus K2 dibuka untuk ditinjau tanpa menimpa entri lama.',
        );
        $k2->assertSessionMissing('replay.preview');
        $case = ConflictCase::query()->where('kind', ConflictKind::K2->value)->sole();
        $this->assertNull($case->resolved_at);
        $this->assertSame((int) $schedule->id, (int) $case->entry_id);
        $this->assertSame(3, DB::table('parse_results')->count());

        $fresh = $schedule->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame('Jl. Manual 9', $fresh->location);
        $this->assertSame('masalah manual', $fresh->problem);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_admin_store_failed_message_preview_then_apply_creates_entry_once(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');
        $message = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 700]);
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);

        $previewResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $message->id]));

        $previewResponse->assertRedirect();
        $previewResponse->assertSessionHas('status', 'Pratinjau proses ulang siap dikonfirmasi.');
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);
        $this->assertNull($payload['entry_id']);
        $this->assertSame('schedule', $payload['entry_type']);
        $this->assertSame(0, $payload['entry_version']);
        $this->assertSame((int) $message->id, $payload['pesan_masuk_id']);
        $this->assertFalse($payload['type_changed']);
        $this->assertNull($payload['conflict_case_id']);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::RAW_SCHEDULE, $encoded);
        $this->assertStringNotContainsString('raw_text', $encoded);
        $this->assertStringNotContainsString('masked_text', $encoded);
        $this->assertStringNotContainsString('Teknisi', $encoded);
        $this->assertStringNotContainsString('KLIEN-DIKENAL-1', $encoded);
        $previewResponse->assertSessionHas('replay.preview', $payload);
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(0, Schedule::query()->count());
        $this->assertSame('gagal', $message->fresh()->status->value);

        $applyResponse = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
        ]);

        $applyResponse->assertRedirect();
        $applyResponse->assertSessionHas('status', 'Entri baru dibuat.');
        $applyResponse->assertSessionHas('replay_result', function (mixed $result) use ($message): bool {
            return is_array($result)
                && ($result['action'] ?? null) === 'created'
                && ($result['entry_type'] ?? null) === 'schedule'
                && (int) ($result['message_id'] ?? 0) === (int) $message->id;
        });
        $applyResponse->assertSessionMissing('replay.preview');

        $schedule = Schedule::query()->sole();
        $this->assertSame(1, $schedule->version);
        $this->assertSame((int) $payload['parse_result_id'], (int) $schedule->parse_result_id);
        $this->assertSame('2026-12-25 03:00:00', $schedule->starts_at?->utc()->format('Y-m-d H:i:s'));
        $freshMessage = $message->fresh();
        $this->assertSame('selesai', $freshMessage->status->value);
        $this->assertNotNull($freshMessage->processed_at);
        $this->assertSame(3, (int) $freshMessage->attempts);
        $this->assertNull($freshMessage->last_error);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->where('source', 'replay')->count());
        $meta = $this->parseResultMeta((int) $payload['parse_result_id']);
        $this->assertNotEmpty($meta['applied_at'] ?? null);
        $this->assertSame('created', $meta['applied_result']['action'] ?? null);

        $again = $this->actingAs($admin)->post(route('replays.apply'));
        $again->assertRedirect();
        $again->assertSessionHas('error', 'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau');
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, DB::table('parse_results')->count());
    }

    public function test_admin_apply_failed_message_preview_rejects_stale_message_status(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');
        $message = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 701]);
        $this->bindAi([self::RAW_SCHEDULE => $this->scheduleEntry()]);

        $previewResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $message->id]));
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);

        DB::table('pesan_masuk')->where('id', $message->id)->update([
            'status' => 'selesai',
            'processed_at' => now('UTC'),
            'last_error' => null,
        ]);

        $applyResponse = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
        ]);

        $applyResponse->assertRedirect();
        $applyResponse->assertSessionHas('error', 'pesan sudah diproses; ulangi pratinjau');
        $applyResponse->assertSessionMissing('replay.preview');
        $this->assertSame(0, Schedule::query()->count());
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertEmpty($this->parseResultMeta((int) $payload['parse_result_id'])['applied_at'] ?? null);
    }

    public function test_admin_store_failed_message_handles_ambiguous_ai_unavailable_invalid_and_non_failed(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');

        $ambiguousRaw = '[12/24, 10:00] Teknisi: Bu X beli ram';
        $ambiguous = $this->failedMessage($ambiguousRaw, ['message_id' => 710]);
        $this->bindAi([
            $ambiguousRaw => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => null, 'bubble_index' => null],
                'kategori' => 'sparepart',
                'nama_barang' => 'ram',
            ]),
        ]);
        $ambiguousResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $ambiguous->id]));
        $ambiguousResponse->assertRedirect();
        $ambiguousResponse->assertSessionHas('status', 'Pesan masih ambigu; konfirmasi dikirim lewat bot.');
        $ambiguousResponse->assertSessionMissing('replay.preview');
        $this->assertSame(1, DB::table('pending_confirmations')->count());
        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(0, Schedule::query()->count());

        $unavailable = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 711]);
        $this->bindUnavailableAi();
        $unavailableResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $unavailable->id]));
        $unavailableResponse->assertRedirect();
        $unavailableResponse->assertSessionHas('error', 'AI sedang tidak tersedia; tidak ada perubahan.');
        $freshUnavailable = $unavailable->fresh();
        $this->assertSame('gagal', $freshUnavailable->status->value);
        $this->assertSame('ai_unavailable', $freshUnavailable->last_error);
        $this->assertSame(1, DB::table('parse_results')->count());

        $invalidRaw = '[12/24, 25:00] Teknisi: Bu X minta servis laptop besok jam 10';
        $invalid = $this->failedMessage($invalidRaw, ['message_id' => 712]);
        $invalidResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $invalid->id]));
        $invalidResponse->assertRedirect();
        $invalidResponse->assertSessionHas('error', 'hasil proses ulang tidak valid; ubah manual');
        $freshInvalid = $invalid->fresh();
        $this->assertSame('gagal', $freshInvalid->status->value);
        $this->assertSame('header_tidak_valid', $freshInvalid->last_error);
        $this->assertSame(1, DB::table('parse_results')->count());

        $selesai = $this->incoming([
            'status' => 'selesai',
            'raw_text' => self::RAW_SCHEDULE,
            'content_hash' => $this->hashFor(self::RAW_SCHEDULE),
            'message_id' => 713,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $nonFailedResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $selesai->id]));
        $nonFailedResponse->assertRedirect();
        $nonFailedResponse->assertSessionHas('error', 'hanya pesan berstatus gagal yang dapat diproses ulang');

        $withoutRaw = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 714, 'raw_text' => null]);
        $withoutRawResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $withoutRaw->id]));
        $withoutRawResponse->assertRedirect();
        $withoutRawResponse->assertSessionHas('error', 'pesan asli sudah dihapus; ubah manual');

        $skipped = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 715, 'status' => 'dilewati']);
        $skippedResponse = $this->actingAs($admin)->post(route('replays.store-failed', ['messageId' => $skipped->id]));
        $skippedResponse->assertRedirect();
        $skippedResponse->assertSessionHas('error', 'pesan asli sudah dihapus; ubah manual');

        $this->assertSame(1, DB::table('parse_results')->count());
        $this->assertSame(0, Schedule::query()->count());
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_admin_type_change_apply_requires_confirm_flag(): void
    {
        $admin = $this->admin();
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

        $previewResponse = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);
        $this->assertTrue($payload['type_changed']);
        $this->assertArrayHasKey('old_starts_at', $payload['diff']);
        $this->assertArrayHasKey('new_amount', $payload['diff']);

        $applyResponse = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
            'confirm_type_change' => false,
        ]);

        $applyResponse->assertRedirect();
        $applyResponse->assertSessionHas('error', 'jenis entri berubah; pilih buat entri baru atau batalkan');
        $applyResponse->assertSessionMissing('replay.preview');
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame('2026-12-25 03:00:00', $schedule->fresh()->starts_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_admin_web_replay_on_referenced_entry_updates_entry_and_keeps_document_unchanged(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $document = Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ]);
        $before = DB::table('documents')->where('id', $document->id)->first();
        $this->assertNotNull($before);
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(['waktu' => ['teks' => 'jam 11', 'bubble_index' => 0]]),
        ]);

        $previewResponse = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));
        $previewResponse->assertSessionHas('status', 'Pratinjau proses ulang siap dikonfirmasi.');
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);

        $applyResponse = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
        ]);

        $applyResponse->assertSessionHas('status', 'Proses ulang diterapkan.');
        $fresh = $schedule->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame('2026-12-25 04:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $after = DB::table('documents')->where('id', $document->id)->first();
        $this->assertSame($before->status, $after->status);
        $this->assertSame($before->number, $after->number);
        $this->assertSame($before->schedule_id, $after->schedule_id);
        $this->assertSame($before->updated_at, $after->updated_at);
        $this->assertSame(1, DB::table('documents')->count());
    }

    public function test_admin_type_change_apply_with_confirm_flag_creates_new_expense(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu X');
        [$schedule] = $this->createScheduleViaMessage(self::RAW_SCHEDULE, $this->scheduleEntry());
        $this->bindAi([
            self::RAW_SCHEDULE => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => '100rb', 'bubble_index' => 0],
                'kategori' => 'transport',
                'status_bayar' => 'sudah',
            ]),
        ]);

        $previewResponse = $this->actingAs($admin)->post(route('replays.store', ['schedule', $schedule->id]));
        $payload = null;
        $previewResponse->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);

        $applyResponse = $this->actingAs($admin)->post(route('replays.apply'), [
            'parse_result_id' => $payload['parse_result_id'],
            'confirm_type_change' => true,
        ]);

        $applyResponse->assertRedirect();
        $applyResponse->assertSessionHas('status', 'Entri baru dibuat.');
        $applyResponse->assertSessionHas('replay_result', function (mixed $result): bool {
            return is_array($result)
                && ($result['action'] ?? null) === 'created'
                && ($result['entry_type'] ?? null) === 'expense'
                && ($result['type_changed'] ?? false) === true;
        });
        $applyResponse->assertSessionMissing('replay.preview');

        $expense = Expense::query()->sole();
        $this->assertSame(100_000, $expense->amount);
        $this->assertSame((int) $client->id, (int) $expense->client_id);
        $this->assertSame(1, $expense->version);
        $this->assertSame((int) $payload['parse_result_id'], (int) $expense->parse_result_id);
        $oldSchedule = $schedule->fresh();
        $this->assertSame(1, $oldSchedule->version);
        $this->assertSame('2026-12-25 03:00:00', $oldSchedule->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'expense')->where('entry_id', $expense->id)->where('source', 'replay')->count());
    }
}
