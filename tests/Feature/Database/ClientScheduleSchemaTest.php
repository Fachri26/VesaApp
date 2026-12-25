<?php

namespace Tests\Feature\Database;

use App\Enums\ClientType;
use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Models\Client;
use App\Models\Contact;
use App\Models\ReminderLog;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertsDatabaseRejections;
use Tests\TestCase;

class ClientScheduleSchemaTest extends TestCase
{
    use AssertsDatabaseRejections, RefreshDatabase;

    public function test_reminder_log_rejects_duplicate_pagi_and_accepts_susulan(): void
    {
        $date = '2026-12-24';

        ReminderLog::create([
            'schedule_id' => null,
            'kind' => 'pagi',
            'date' => $date,
        ]);

        $this->assertDatabaseRejects(fn () => ReminderLog::create([
            'schedule_id' => null,
            'kind' => 'pagi',
            'date' => $date,
        ]), '23505');

        $schedule = Schedule::factory()->create();

        ReminderLog::create([
            'schedule_id' => $schedule->id,
            'kind' => 'susulan_30',
            'date' => $date,
        ]);

        $this->assertSame(2, ReminderLog::query()->whereDate('date', $date)->count());
    }

    public function test_reminder_log_enforces_kind_and_schedule_check(): void
    {
        $schedule = Schedule::factory()->create();

        $this->assertDatabaseRejects(fn () => DB::table('pengingat_log')->insert([
            'schedule_id' => $schedule->id,
            'kind' => 'pagi',
            'date' => '2026-12-24',
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('pengingat_log')->insert([
            'schedule_id' => null,
            'kind' => 'susulan_30',
            'date' => '2026-12-24',
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('pengingat_log')->insert([
            'schedule_id' => null,
            'kind' => 'lainnya',
            'date' => '2026-12-24',
        ]), '23514');
    }

    public function test_contact_can_link_to_two_clients_and_client_to_two_contacts(): void
    {
        $contactA = Contact::factory()->create();
        $contactB = Contact::factory()->create();
        $client = Client::factory()->perorangan()->create();
        $otherClient = Client::factory()->instansi()->create();

        $client->contacts()->attach([$contactA->id, $contactB->id]);
        $otherClient->contacts()->attach($contactA->id);

        $this->assertSame(2, $client->contacts()->count());
        $this->assertSame(2, $contactA->clients()->count());
        $this->assertSame(1, $contactB->clients()->count());
    }

    public function test_contact_alias_is_unique_per_contact_only(): void
    {
        $contactA = Contact::factory()->create();
        $contactB = Contact::factory()->create();

        DB::table('contact_aliases')->insert([
            'contact_id' => $contactA->id,
            'alias' => 'Bu Ani',
        ]);

        $this->assertDatabaseRejects(fn () => DB::table('contact_aliases')->insert([
            'contact_id' => $contactA->id,
            'alias' => 'Bu Ani',
        ]), '23505');

        DB::table('contact_aliases')->insert([
            'contact_id' => $contactB->id,
            'alias' => 'Bu Ani',
        ]);

        $this->assertSame(2, DB::table('contact_aliases')->where('alias', 'Bu Ani')->count());
    }

    public function test_client_type_default_due_days_and_merge_foreign_key(): void
    {
        DB::table('clients')->insert([
            'type' => 'perorangan',
            'name' => 'Klien Uji',
        ]);

        $client = Client::query()->where('name', 'Klien Uji')->firstOrFail();
        $this->assertSame(7, $client->default_due_days);
        $this->assertSame(ClientType::Perorangan, $client->type);

        $merged = Client::factory()->create([
            'default_due_days' => null,
            'merged_into_id' => $client->id,
        ]);

        $this->assertNull($merged->default_due_days);
        $this->assertTrue($merged->mergedInto->is($client));

        $this->assertDatabaseRejects(fn () => DB::table('clients')->insert([
            'type' => 'badan_usaha',
            'name' => 'Tipe Salah',
        ]), '23514');
    }

    public function test_schedule_constraints_and_generated_code(): void
    {
        $first = Schedule::factory()->create();
        $second = Schedule::factory()->create();

        $this->assertMatchesRegularExpression('/^J-\d+$/', $first->code);
        $this->assertMatchesRegularExpression('/^J-\d+$/', $second->code);
        $this->assertNotSame($first->code, $second->code);
        $this->assertInstanceOf(JobType::class, $first->job_type);
        $this->assertSame(ScheduleStatus::Terjadwal, $first->status);

        $belumSepakat = Schedule::factory()->belumSepakat()->create();
        $this->assertNull($belumSepakat->starts_at);

        $this->assertDatabaseRejects(fn () => DB::table('schedules')->insert([
            'code' => 'J-X1',
            'client_id' => $first->client_id,
            'job_type' => 'laptop_komputer',
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
            'starts_at' => null,
            'version' => 1,
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('schedules')->insert([
            'code' => 'J-X2',
            'client_id' => $first->client_id,
            'job_type' => 'servis_ac',
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
            'starts_at' => now('UTC'),
            'version' => 1,
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('schedules')->insert([
            'code' => 'J-X3',
            'client_id' => $first->client_id,
            'job_type' => 'cctv',
            'duration_min' => 0,
            'time_exact' => true,
            'status' => 'terjadwal',
            'starts_at' => now('UTC'),
            'version' => 1,
        ]), '23514');

        $this->assertDatabaseRejects(fn () => DB::table('schedules')->insert([
            'code' => $first->code,
            'client_id' => $first->client_id,
            'job_type' => 'cctv',
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
            'starts_at' => now('UTC'),
            'version' => 1,
        ]), '23505');
    }
}
