<?php

namespace Tests\Acceptance;

use App\Enums\EntryType;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Models\Expense;
use App\Models\Schedule;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Replay\ReplayService;
use App\Support\Wib;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class ReplayAcceptanceTest extends AcceptanceTestCase
{
    private const RAW_SCHEDULE = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET TIME ZONE 'UTC'");
    }

    public function test_k_proses_ulang_pesan_sama_membuat_versi_baru_pada_entri_yang_sama(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->client('Bu Contoh');

        [$schedule] = $this->createScheduleViaMessage(
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 10', 'servis laptop'),
            301,
        );
        $originalParseResultId = (int) $schedule->parse_result_id;
        $this->assertSame(1, (int) $schedule->version);
        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, DB::table('parse_results')->count());

        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 11', 'servis baru'),
        );

        $this->assertSame((int) $schedule->id, $preview->entryId);
        $this->assertSame(EntryType::Schedule, $preview->entryType);
        $this->assertSame(1, $preview->entryVersion);
        $this->assertNull($preview->conflictCaseId);
        $this->assertSame(2, DB::table('parse_results')->count());
        $this->assertSame(1, (int) $schedule->fresh()->version);

        $result = app(ReplayService::class)->apply($preview, 'admin@contoh.test');

        $this->assertSame('updated', $result['action']);
        $this->assertSame((int) $schedule->id, $result['entry_id']);
        $this->assertSame((string) $schedule->code, $result['entry_code']);
        $this->assertSame(2, $result['version']);
        $this->assertSame(1, Schedule::query()->count());

        $fresh = $schedule->fresh();
        $this->assertSame(2, (int) $fresh->version);
        $this->assertSame('2026-12-28 11:00', Wib::fromUtc($fresh->starts_at)->format('Y-m-d H:i'));
        $this->assertSame('servis baru', $fresh->problem);
        $this->assertSame($originalParseResultId, (int) $fresh->parse_result_id);

        $version = DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->where('entry_id', $schedule->id)
            ->where('version', 2)
            ->first();
        $this->assertNotNull($version);
        $this->assertSame('replay', $version->source);
        $this->assertSame($preview->parseResultId, (int) $version->parse_result_id);
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertNotEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'pratinjau proses ulang sudah diterapkan',
        );
        $this->assertSame(2, (int) $schedule->fresh()->version);
    }

    public function test_k_entri_edit_manual_membuka_k2_dan_tidak_tertimpa_tanpa_perbandingan(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->client('Bu Contoh');

        [$schedule] = $this->createScheduleViaMessage(
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 10', 'servis laptop'),
            311,
        );
        $schedule = $this->manualEdit($schedule, [
            'problem' => 'masalah hasil edit manual',
            'location' => 'Jl. Manual No. 9',
        ]);
        $this->assertSame(2, (int) $schedule->version);

        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 11', 'servis baru'),
        );

        $this->assertNotNull($preview->conflictCaseId);
        $case = DB::table('conflict_cases')->where('id', $preview->conflictCaseId)->first();
        $this->assertNotNull($case);
        $this->assertSame('K2', $case->kind);
        $this->assertSame('schedule', $case->entry_type);
        $this->assertSame((int) $schedule->id, (int) $case->entry_id);
        $this->assertNull($case->resolved_at);

        $unchanged = $schedule->fresh();
        $this->assertSame(2, (int) $unchanged->version);
        $this->assertSame('masalah hasil edit manual', $unchanged->problem);
        $this->assertSame('Jl. Manual No. 9', $unchanged->location);
        $this->assertSame('2026-12-28 10:00', Wib::fromUtc($unchanged->starts_at)->format('Y-m-d H:i'));
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());

        $admin = $this->admin();
        $resolved = app(ConflictCaseService::class)->resolve((int) $case->id, 'A', $admin);

        $this->assertSame('A', $resolved->chosen_option);
        $this->assertNotNull($resolved->resolved_at);
        $still = $schedule->fresh();
        $this->assertSame(2, (int) $still->version);
        $this->assertSame('masalah hasil edit manual', $still->problem);
        $this->assertSame('Jl. Manual No. 9', $still->location);
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, Schedule::query()->count());
    }

    public function test_q_keluaran_ai_dengan_nomor_mentah_dan_nomor_telepon_ditolak_tanpa_tersimpan(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->client('Bu Contoh');

        $rawNomorMentah = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        $rawNomorTelepon = '[27/12, 09:05] Teknisi: besok jam 11 servis laptop Bu Contoh';
        $entryNomorMentah = $this->buContohScheduleEntry('jam 10', 'servis laptop');
        $entryNomorMentah['nomor_mentah'] = '081234567890';
        $entryNomorTelepon = $this->buContohScheduleEntry('jam 11', 'hubungi 081234567890');

        $this->bindAi([
            $rawNomorMentah => $entryNomorMentah,
            $rawNomorTelepon => $entryNomorTelepon,
        ]);

        $first = $this->incoming([
            'raw_text' => $rawNomorMentah,
            'content_hash' => $this->hashFor($rawNomorMentah),
            'message_id' => 321,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($first);

        $second = $this->incoming([
            'raw_text' => $rawNomorTelepon,
            'content_hash' => $this->hashFor($rawNomorTelepon),
            'message_id' => 322,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($second);

        $this->assertSame('gagal', $first->fresh()->status->value);
        $this->assertSame('invalid_output', $first->fresh()->last_error);
        $this->assertSame('gagal', $second->fresh()->status->value);
        $this->assertSame('invalid_output', $second->fresh()->last_error);

        $this->assertSame(0, Schedule::query()->count());
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(0, DB::table('parse_results')->count());
        $this->assertSame(0, DB::table('parse_results')->where('result', 'like', '%nomor_mentah%')->count());
        $this->assertSame(0, DB::table('parse_results')->where('result', 'like', '%081234567890%')->count());
    }

    public function test_q_pratinjau_basi_setelah_versi_entri_berubah_ditolak_tanpa_perubahan(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->client('Bu Contoh');

        [$schedule] = $this->createScheduleViaMessage(
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 10', 'servis laptop'),
            331,
        );
        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 11', 'servis baru'),
        );

        $edited = $this->manualEdit($schedule, ['problem' => 'edit lain']);
        $this->assertSame(2, (int) $edited->version);

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'versi entri sudah berubah; ulangi pratinjau',
        );

        $fresh = $schedule->fresh();
        $this->assertSame(2, (int) $fresh->version);
        $this->assertSame('edit lain', $fresh->problem);
        $this->assertSame('2026-12-28 10:00', Wib::fromUtc($fresh->starts_at)->format('Y-m-d H:i'));
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'schedule.updated')->where('entry_id', $schedule->id)->count());
        $this->assertEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);
    }

    public function test_q_pratinjau_kedaluwarsa_ditolak_tanpa_perubahan(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);
        $this->client('Bu Contoh');

        [$schedule] = $this->createScheduleViaMessage(
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 10', 'servis laptop'),
            341,
        );
        $preview = $this->previewSchedule(
            $schedule,
            self::RAW_SCHEDULE,
            $this->buContohScheduleEntry('jam 11', 'servis baru'),
        );

        $this->freezeWib('2026-12-27 09:31:00');

        $this->assertReplayThrows(
            StaleReplayPreviewException::class,
            fn () => app(ReplayService::class)->apply($preview, 'admin@contoh.test'),
            'pratinjau proses ulang kedaluwarsa; ulangi pratinjau',
        );

        $fresh = $schedule->fresh();
        $this->assertSame(1, (int) $fresh->version);
        $this->assertSame('servis laptop', $fresh->problem);
        $this->assertSame('2026-12-28 10:00', Wib::fromUtc($fresh->starts_at)->format('Y-m-d H:i'));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertEmpty($this->parseResultMeta($preview->parseResultId)['applied_at'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function buContohScheduleEntry(string $time, string $problem): array
    {
        return $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => $time, 'bubble_index' => 0],
            'masalah' => $problem,
        ]);
    }
}
