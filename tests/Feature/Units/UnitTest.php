<?php

namespace Tests\Feature\Units;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use App\Models\Client;
use App\Models\Schedule;
use App\Models\Unit;
use App\Models\User;
use App\Policies\UnitPolicy;
use App\Services\Audit\VersionMismatchException;
use App\Services\Units\UnitService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Tests\TestCase;

class UnitTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_membuat_unit_dari_jadwal_klien_menghasilkan_kode_status_dan_checklist_default(): void
    {
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $service = app(UnitService::class);

        $unit = $service->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ], 'admin@contoh.test', 'admin');

        $this->assertMatchesRegularExpression('/^U-\d+$/', $unit->code);
        $this->assertSame(UnitStatus::Diterima, $unit->fresh()->status);
        $checklist = $unit->fresh()->checklist;
        $this->assertSame(['unit'], $checklist['bawaan']);
        $this->assertSame([], $checklist['kurang']);
        $this->assertSame([], $checklist['lebih']);
        $this->assertSame(['bawaan', 'kurang', 'lebih'], array_values(array_intersect(['bawaan', 'kurang', 'lebih'], array_keys($checklist))));
        $this->assertNull($unit->fresh()->collected_at);
        $this->assertSame(1, $unit->fresh()->version);
        $this->assertSame($client->id, $unit->fresh()->client_id);
        $this->assertSame($schedule->id, $unit->fresh()->schedule_id);

        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
            'version' => 1,
            'source' => 'admin',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'unit.created',
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
        ]);

        $second = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $this->assertMatchesRegularExpression('/^U-\d+$/', $second->code);
        $this->assertNotSame($unit->code, $second->code);
    }

    public function test_menambah_kurang_dan_lebih_menyimpan_checklist_dan_menaikkan_versi(): void
    {
        $client = Client::factory()->create();
        $service = app(UnitService::class);
        $unit = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');

        $updated = $service->addChecklistItem($unit, 'kurang', 'tas', 1, 'admin@contoh.test', 'admin');

        $this->assertSame(['tas'], $updated->fresh()->checklist['kurang']);
        $this->assertSame(2, $updated->fresh()->version);
        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
            'version' => 2,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'unit.updated',
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
        ]);

        $again = $service->addChecklistItem($updated, 'lebih', 'kabel', 2, 'admin@contoh.test', 'admin');
        $this->assertSame(['kabel'], $again->fresh()->checklist['lebih']);
        $this->assertSame(3, $again->fresh()->version);

        try {
            $service->addChecklistItem($again, 'lebih', 'TAS', 3, 'admin@contoh.test', 'admin');
            $this->fail('Barang yang sama di kurang dan lebih seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->addChecklistItem($again, 'kurang', 'tas', 3, 'admin@contoh.test', 'admin');
            $this->fail('Barang ganda dalam satu daftar seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $service->addChecklistItem($again, 'kurang', str_repeat('a', 101), 3, 'admin@contoh.test', 'admin');
    }

    public function test_rantai_transisi_lengkap_menulis_log_mengisi_collected_at_dan_menolak_transisi_tidak_sah(): void
    {
        $client = Client::factory()->create();
        $service = app(UnitService::class);
        $unit = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');

        $unit = $service->transition($unit, UnitStatus::Diagnosa, 1, 'admin@contoh.test', 'admin');
        $unit = $service->transition($unit, UnitStatus::MenungguPersetujuan, 2, 'admin@contoh.test', 'admin');
        $unit = $service->transition(
            $unit,
            UnitStatus::Dikerjakan,
            3,
            'admin@contoh.test',
            'admin',
            350000,
            UnitNoteChannel::Whatsapp,
            'Setuju via chat',
        );
        $unit = $service->transition($unit, UnitStatus::Selesai, 4, 'admin@contoh.test', 'admin');
        $unit = $service->transition($unit, UnitStatus::Diambil, 5, 'admin@contoh.test', 'admin');

        $this->assertSame(UnitStatus::Diambil, $unit->fresh()->status);
        $this->assertNotNull($unit->fresh()->collected_at);
        $this->assertSame(6, $unit->fresh()->version);

        $logs = $unit->statusLogs()->orderBy('id')->get();
        $this->assertCount(5, $logs);
        $this->assertSame(
            ['diagnosa', 'menunggu_persetujuan', 'dikerjakan', 'selesai', 'diambil'],
            $logs->map(fn ($log) => $log->status->value)->all(),
        );
        $this->assertSame(
            ['admin@contoh.test'],
            $logs->pluck('actor')->unique()->values()->all(),
        );
        $this->assertTrue($logs->every(fn ($log) => $log->created_at !== null));

        $approvalLog = $logs->firstWhere('status', UnitStatus::Dikerjakan);
        $this->assertSame(350000, $approvalLog->approved_amount);
        $this->assertSame(UnitNoteChannel::Whatsapp, $approvalLog->channel);

        $this->assertSame(5, DB::table('audit_logs')->where('action', 'unit_status_changed')->where('entry_id', $unit->id)->count());
        $this->assertSame(6, DB::table('entry_versions')->where('entry_type', 'unit')->where('entry_id', $unit->id)->count());

        $jumpUnit = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $jumpUnit = $service->transition($jumpUnit, UnitStatus::Diagnosa, 1, 'admin@contoh.test', 'admin');
        $jumpUnit = $service->transition($jumpUnit, UnitStatus::MenungguPersetujuan, 2, 'admin@contoh.test', 'admin');
        $jumpUnit = $service->transition($jumpUnit, UnitStatus::Dikerjakan, 3, 'admin@contoh.test', 'admin');

        try {
            $service->transition($jumpUnit, UnitStatus::Diambil, 4, 'admin@contoh.test', 'admin');
            $this->fail('Lompatan ke diambil dari dikerjakan seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->transition($jumpUnit, UnitStatus::Diagnosa, 4, 'admin@contoh.test', 'admin');
            $this->fail('Transisi mundur seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->transition($jumpUnit, UnitStatus::Selesai, 3, 'admin@contoh.test', 'admin');
            $this->fail('Versi basi seharusnya ditolak.');
        } catch (VersionMismatchException) {
            $this->addToAssertionCount(1);
        }

        $jumpUnit = $service->transition($jumpUnit, UnitStatus::Selesai, 4, 'admin@contoh.test', 'admin');
        $jumpUnit = $service->transition($jumpUnit, UnitStatus::Diambil, 5, 'admin@contoh.test', 'admin');

        try {
            $service->transition($jumpUnit, UnitStatus::Diterima, 6, 'admin@contoh.test', 'admin');
            $this->fail('Diambil bersifat final.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_rantai_transisi_dengan_jam_beku_mencatat_created_at_dan_collected_at_utc(): void
    {
        $client = Client::factory()->create();
        $service = app(UnitService::class);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 10:00:00', 'UTC'));
        $unit = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $this->assertEquals(
            ['bawaan' => ['unit'], 'kurang' => [], 'lebih' => []],
            $unit->fresh()->checklist,
        );

        $unit = $service->addChecklistItem($unit, 'kurang', 'tas', 1, 'admin@contoh.test', 'admin');
        $this->assertEquals(
            ['bawaan' => ['unit'], 'kurang' => ['tas'], 'lebih' => []],
            $unit->fresh()->checklist,
        );

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 10:05:00', 'UTC'));
        $unit = $service->transition($unit, UnitStatus::Diagnosa, 2, 'admin@contoh.test', 'admin');
        $this->assertNull($unit->fresh()->collected_at);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 10:10:00', 'UTC'));
        $unit = $service->transition($unit, UnitStatus::MenungguPersetujuan, 3, 'admin@contoh.test', 'admin');

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 10:15:00', 'UTC'));
        $unit = $service->transition(
            $unit,
            UnitStatus::Dikerjakan,
            4,
            'admin@contoh.test',
            'admin',
            350000,
            UnitNoteChannel::Whatsapp,
        );

        try {
            $service->transition($unit, UnitStatus::Diambil, 5, 'admin@contoh.test', 'admin');
            $this->fail('Lompatan Dikerjakan ke Diambil seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->transition($unit, UnitStatus::Diagnosa, 5, 'admin@contoh.test', 'admin');
            $this->fail('Transisi mundur Dikerjakan ke Diagnosa seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $afterRejects = $unit->fresh();
        $this->assertSame(UnitStatus::Dikerjakan, $afterRejects->status);
        $this->assertSame(5, $afterRejects->version);
        $this->assertNull($afterRejects->collected_at);
        $this->assertSame(3, $unit->statusLogs()->count());

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 10:20:00', 'UTC'));
        $unit = $service->transition($afterRejects, UnitStatus::Selesai, 5, 'admin@contoh.test', 'admin');

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 10:25:00', 'UTC'));
        $unit = $service->transition($unit, UnitStatus::Diambil, 6, 'admin@contoh.test', 'admin');

        $logs = $unit->statusLogs()->orderBy('id')->get();
        $this->assertCount(5, $logs);
        $this->assertSame(
            ['diagnosa', 'menunggu_persetujuan', 'dikerjakan', 'selesai', 'diambil'],
            $logs->map(fn ($log) => $log->status->value)->all(),
        );
        $this->assertSame(
            ['admin@contoh.test'],
            $logs->pluck('actor')->unique()->values()->all(),
        );
        $this->assertSame(
            [
                '2026-12-30 10:05:00',
                '2026-12-30 10:10:00',
                '2026-12-30 10:15:00',
                '2026-12-30 10:20:00',
                '2026-12-30 10:25:00',
            ],
            $logs->map(fn ($log) => $log->created_at->utc()->format('Y-m-d H:i:s'))->all(),
        );
        $this->assertSame(
            '2026-12-30 10:25:00',
            $unit->fresh()->collected_at->utc()->format('Y-m-d H:i:s'),
        );
    }

    public function test_transisi_tanpa_persetujuan_dan_pencatatan_persetujuan_bot(): void
    {
        $client = Client::factory()->create();
        $service = app(UnitService::class);
        $unit = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $unit = $service->transition($unit, UnitStatus::Diagnosa, 1, 'admin@contoh.test', 'admin');
        $unit = $service->transition($unit, UnitStatus::MenungguPersetujuan, 2, 'admin@contoh.test', 'admin');
        $unit = $service->transition($unit, UnitStatus::Dikerjakan, 3, 'admin@contoh.test', 'admin');

        $log = $unit->statusLogs()->where('status', 'dikerjakan')->firstOrFail();
        $this->assertNull($log->approved_amount);
        $this->assertNull($log->channel);

        $approval = $service->recordApproval($unit, 350000, UnitNoteChannel::Whatsapp, 'Bu Sari');

        $this->assertSame(UnitStatus::Dikerjakan, $unit->fresh()->status);
        $this->assertSame(4, $unit->fresh()->version);
        $this->assertSame(UnitStatus::Dikerjakan, $approval->fresh()->status);
        $this->assertSame(350000, $approval->fresh()->approved_amount);
        $this->assertSame(UnitNoteChannel::Whatsapp, $approval->fresh()->channel);
        $this->assertSame('Bu Sari', $approval->fresh()->actor);

        $this->expectException(InvalidArgumentException::class);
        $service->recordApproval($unit, 350000, UnitNoteChannel::Whatsapp, 'Bu Sari');
    }

    public function test_skema_menolak_checklist_tidak_sah_dan_kombinasi_status_collected_at(): void
    {
        $client = Client::factory()->create();

        $this->assertQueryFails(fn () => $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":[],"lebih":[]}', 'diambil', null));
        $this->assertQueryFails(fn () => $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":[],"lebih":[]}', 'diterima', '2026-12-30 10:00:00+00'));
        $this->assertQueryFails(fn () => $this->rawInsertUnit($client->id, '{"bawaan":["unit","charger"],"kurang":[],"lebih":[]}'));
        $this->assertQueryFails(fn () => $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":["'.str_repeat('x', 101).'"],"lebih":[]}'));
        $this->assertQueryFails(fn () => $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":'.json_encode(array_fill(0, 51, 'a')).',"lebih":[]}'));
        $this->assertQueryFails(fn () => $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":[],"lebih":[]}', 'utang', null));

        $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":["tas"],"lebih":[]}');
        $this->rawInsertUnit($client->id, '{"bawaan":["unit"],"kurang":[],"lebih":[]}', 'diambil', '2026-12-30 10:00:00+00');
        $this->assertSame(2, Unit::query()->count());
    }

    public function test_policy_hanya_admin(): void
    {
        $admin = User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin-unit@contoh.test',
            'role' => 'admin',
        ]);
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer-unit@contoh.test',
            'role' => 'developer',
        ]);
        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');

        foreach (['viewAny', 'create'] as $ability) {
            $this->assertTrue(Gate::forUser($admin)->allows($ability, UnitPolicy::class));
            $this->assertTrue(Gate::forUser($developer)->denies($ability, UnitPolicy::class));
        }

        foreach (['view', 'update', 'storeNote', 'transition', 'approve'] as $ability) {
            $this->assertTrue(Gate::forUser($admin)->allows($ability, $unit));
            $this->assertTrue(Gate::forUser($developer)->denies($ability, $unit));
        }
    }

    public function test_enum_status_dan_urutan_transisi(): void
    {
        $this->assertSame(
            ['diterima', 'diagnosa', 'menunggu_persetujuan', 'dikerjakan', 'selesai', 'diambil'],
            UnitStatus::values(),
        );
        $this->assertTrue(UnitStatus::Diterima->canTransitionTo(UnitStatus::Diagnosa));
        $this->assertTrue(UnitStatus::Diterima->canTransitionTo(UnitStatus::Dikerjakan));
        $this->assertFalse(UnitStatus::Dikerjakan->canTransitionTo(UnitStatus::Diambil));
        $this->assertTrue(UnitStatus::Selesai->canTransitionTo(UnitStatus::Diambil));
        $this->assertFalse(UnitStatus::Diambil->canTransitionTo(UnitStatus::Selesai));
        $this->assertFalse(UnitStatus::Selesai->canTransitionTo(UnitStatus::Dikerjakan));
        $this->assertSame(['telegram', 'whatsapp', 'tatap_muka', 'telepon', 'lainnya'], UnitNoteChannel::values());
    }

    private function rawInsertUnit(
        int $clientId,
        string $checklistJson,
        string $status = 'diterima',
        ?string $collectedAt = null,
    ): void {
        $code = 'U-raw-'.bin2hex(random_bytes(4));
        $collected = $collectedAt === null ? 'NULL' : "'".$collectedAt."'";

        DB::statement(
            "INSERT INTO units (code, client_id, checklist, status, collected_at) VALUES (?, ?, CAST(? AS jsonb), ?, {$collected})",
            [$code, $clientId, $checklistJson, $status],
        );
    }

    private function assertQueryFails(callable $callback): void
    {
        try {
            DB::transaction(static function () use ($callback): void {
                $callback();
            });
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Query seharusnya ditolak oleh constraint PostgreSQL.');
    }
}
