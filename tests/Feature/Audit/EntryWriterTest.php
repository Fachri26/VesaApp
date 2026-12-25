<?php

namespace Tests\Feature\Audit;

use App\Enums\EntryType;
use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Models\Client;
use App\Models\Schedule;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryVersionService;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class EntryWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_update_increments_version_and_writes_one_version_and_one_audit(): void
    {
        $schedule = Schedule::factory()->create([
            'problem' => 'Laptop mati',
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $updated = app(EntryWriter::class)->update(
            $schedule,
            1,
            [
                'problem' => 'Ganti adaptor',
                'status' => 'tentatif',
            ],
            'admin@vesa.test',
            'admin',
            null,
        );

        $this->assertSame(2, $updated->version);
        $this->assertSame('Ganti adaptor', $updated->problem);
        $this->assertSame(ScheduleStatus::Tentatif, $updated->status);

        $versions = DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->get();
        $this->assertCount(1, $versions);

        $version = $versions->first();
        $this->assertSame(2, $version->version);
        $this->assertSame('admin', $version->source);
        $this->assertNull($version->parse_result_id);

        $snapshot = json_decode($version->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($schedule->id, $snapshot['id']);
        $this->assertSame('Ganti adaptor', $snapshot['problem']);
        $this->assertSame('tentatif', $snapshot['status']);
        $this->assertSame(2, $snapshot['version']);

        $audits = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->get();
        $this->assertCount(1, $audits);

        $audit = $audits->first();
        $this->assertSame('admin@vesa.test', $audit->actor);
        $this->assertSame('schedule.updated', $audit->action);

        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertEquals([
            'problem' => ['from' => 'Laptop mati', 'to' => 'Ganti adaptor'],
            'status' => ['from' => 'terjadwal', 'to' => 'tentatif'],
        ], $changes);
    }

    public function test_stale_expected_version_throws_with_latest_data_without_partial_writes(): void
    {
        $schedule = Schedule::factory()->create([
            'problem' => 'Awal',
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $writer = app(EntryWriter::class);

        $writer->update($schedule, 1, ['problem' => 'Pertama'], 'bot', 'bot');

        try {
            $writer->update($schedule, 1, ['problem' => 'Kedua'], 'admin', 'admin');
            $this->fail('Update dengan expectedVersion lama seharusnya ditolak.');
        } catch (VersionMismatchException $exception) {
            $this->assertSame(2, $exception->currentVersion);
            $this->assertSame('Pertama', $exception->latestData()['problem']);
            $this->assertSame(2, $exception->latestData()['version']);
        }

        $this->assertSame(2, $schedule->fresh()->version);
        $this->assertSame('Pertama', $schedule->fresh()->problem);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
    }

    public function test_empty_diff_does_not_increment_version_or_write_history(): void
    {
        $schedule = Schedule::factory()->create([
            'problem' => 'Tetap',
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $result = app(EntryWriter::class)->update(
            $schedule,
            1,
            ['problem' => 'Tetap'],
            'admin',
            'admin',
        );

        $this->assertSame(1, $result->version);
        $this->assertSame(1, $schedule->fresh()->version);
        $this->assertSame(0, DB::table('entry_versions')->count());
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_was_manually_edited_depends_on_admin_source(): void
    {
        $schedule = Schedule::factory()->create([
            'problem' => 'Awal',
            'status' => ScheduleStatus::Terjadwal->value,
        ]);

        $writer = app(EntryWriter::class);
        $versions = app(EntryVersionService::class);

        $writer->update($schedule, 1, ['problem' => 'Dari bot'], 'bot', 'bot');
        $this->assertFalse($versions->wasManuallyEdited(EntryType::Schedule, $schedule->id));

        $writer->update($schedule->fresh(), 2, ['problem' => 'Dari admin'], 'admin', 'admin');
        $this->assertTrue($versions->wasManuallyEdited(EntryType::Schedule, $schedule->id));
    }

    public function test_create_writes_version_one_and_audit_through_service(): void
    {
        $client = Client::factory()->create();

        $schedule = new Schedule([
            'client_id' => $client->id,
            'job_type' => JobType::Cctv->value,
            'starts_at' => now('UTC')->addDay(),
            'duration_min' => 60,
            'time_exact' => true,
            'location' => 'Rumah Uji',
            'problem' => 'Pasang kamera',
            'status' => ScheduleStatus::Terjadwal->value,
            'reminder_enabled' => true,
        ]);

        $created = app(EntryWriter::class)->create($schedule, 'telegram:1001', 'bot');

        $this->assertSame(1, $created->version);
        $this->assertMatchesRegularExpression('/^J-\d+$/', $created->code);

        $version = DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $created->id)->first();
        $this->assertNotNull($version);
        $this->assertSame(1, $version->version);
        $this->assertSame('bot', $version->source);

        $audit = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $created->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame('schedule.created', $audit->action);
    }

    public function test_invalid_source_is_rejected(): void
    {
        $schedule = Schedule::factory()->create();

        $this->expectException(InvalidArgumentException::class);
        app(EntryWriter::class)->update($schedule, 1, ['problem' => 'X'], 'admin', 'robot');
    }

    public function test_audit_logger_redacts_secret_fields(): void
    {
        app(AuditLogger::class)->log('admin', 'test_redaction', [
            'password' => ['from' => 'lama', 'to' => 'baru'],
            'raw_text' => ['from' => 'rahasia', 'to' => 'rahasia2'],
            'api_token' => ['from' => 'abc', 'to' => 'def'],
            'problem' => ['from' => 'A', 'to' => 'B'],
        ]);

        $audit = DB::table('audit_logs')->where('action', 'test_redaction')->firstOrFail();
        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);

        $this->assertEquals('[REDACTED]', $changes['password']);
        $this->assertEquals('[REDACTED]', $changes['raw_text']);
        $this->assertEquals('[REDACTED]', $changes['api_token']);
        $this->assertEquals(['from' => 'A', 'to' => 'B'], $changes['problem']);
    }
}
