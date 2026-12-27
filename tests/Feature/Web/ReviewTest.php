<?php

namespace Tests\Feature\Web;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Replay\ReplayTestHelpers;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshDatabase;
    use ReplayTestHelpers;

    private const RAW_SCHEDULE = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareReplayEnvironment();
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
    }

    protected function tearDown(): void
    {
        $this->unfreeze();
        parent::tearDown();
    }

    public function test_empat_tab_menghitung_baris_dan_badge_dihitung_ulang_saat_bentrok_diselesaikan(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu Sari');
        $category = $this->transportCategory();

        $scheduleWaiting = $this->waitingSchedule($client);
        $expenseWaiting = $this->waitingExpense($client, $category);
        $notAgreed = Schedule::factory()->belumSepakat()->create([
            'client_id' => $client->id,
            'status' => 'belum_sepakat',
            'version' => 1,
        ]);

        $conflicts = app(ConflictCaseService::class);
        $caseA = $conflicts->open(ConflictKind::K1, EntryType::Schedule, (int) $scheduleWaiting->id, []);
        $caseB = $conflicts->open(ConflictKind::K1, EntryType::Schedule, (int) $notAgreed->id, []);
        $failed = $this->failedMessage('Pesan rahasia yang gagal', [
            'message_id' => 701,
            'last_error' => 'header_tidak_valid',
        ]);

        $this->actingAs($admin)
            ->get('/perlu-ditinjau')
            ->assertOk()
            ->assertInertia(function ($page) use ($scheduleWaiting, $expenseWaiting) {
                $page->component('Review/Index')
                    ->where('tab', 'menunggu_konfirmasi')
                    ->where('counts.menunggu_konfirmasi', 2)
                    ->where('counts.belum_sepakat', 1)
                    ->where('counts.bentrok', 2)
                    ->where('counts.pesan_gagal', 1)
                    ->where('counts.total', 6)
                    ->where('nav.reviewCount', 6);

                $props = $page->toArray()['props'];
                $this->assertCount(2, $props['rows']);
                $ids = array_map(static fn (array $row): int => (int) $row['id'], $props['rows']);
                $this->assertContains((int) $scheduleWaiting->id, $ids);
                $this->assertContains((int) $expenseWaiting->id, $ids);
                $this->assertArrayNotHasKey('raw_text', $props);
                $encoded = json_encode($props, JSON_THROW_ON_ERROR);
                $this->assertStringNotContainsString('Pesan rahasia yang gagal', $encoded);
                $this->assertStringNotContainsString('raw_text', $encoded);
                $this->assertStringNotContainsString('masked_text', $encoded);
            });

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=belum_sepakat')
            ->assertOk()
            ->assertInertia(function ($page) use ($notAgreed) {
                $page->where('tab', 'belum_sepakat')
                    ->where('counts.total', 6)
                    ->where('nav.reviewCount', 6)
                    ->where('rows.0.id', $notAgreed->id);
            });

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=bentrok')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->where('tab', 'bentrok')
                    ->where('counts.bentrok', 2)
                    ->where('nav.reviewCount', 6);
                $props = $page->toArray()['props'];
                $this->assertCount(2, $props['rows']);
                $this->assertSame('K1', $props['rows'][0]['kind']);
                $this->assertNotEmpty($props['rows'][0]['options']);
                $this->assertTrue($props['rows'][0]['options'][0]['is_default']);
            });

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=pesan_gagal')
            ->assertOk()
            ->assertInertia(function ($page) use ($failed) {
                $page->where('tab', 'pesan_gagal')
                    ->where('counts.pesan_gagal', 1)
                    ->where('nav.reviewCount', 6)
                    ->where('rows.0.message_id', $failed->id)
                    ->where('rows.0.remaining_days', 30)
                    ->where('rows.0.can_replay', true);
            });

        $this->actingAs($admin)
            ->from('/perlu-ditinjau?tab=bentrok')
            ->post("/perlu-ditinjau/bentrok/{$caseA->id}/selesaikan", ['option' => 'C'])
            ->assertRedirect('/perlu-ditinjau?tab=bentrok')
            ->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $this->assertNotNull($caseA->fresh()->resolved_at);
        $this->assertNull($caseB->fresh()->resolved_at);

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=bentrok')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->where('counts.bentrok', 1)
                    ->where('counts.total', 5)
                    ->where('nav.reviewCount', 5);
                $this->assertCount(1, $page->toArray()['props']['rows']);
            });
    }

    public function test_konfirmasi_jadwal_menjadi_terjadwal_atau_tentatif_dengan_satu_audit_dan_versi_naik(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu Sari');

        $exact = Schedule::factory()->create([
            'client_id' => $client->id,
            'status' => 'menunggu_konfirmasi',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-25 10:00')),
            'window_end' => null,
            'time_exact' => true,
            'version' => 1,
        ]);

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/konfirmasi/schedule/{$exact->id}", ['version' => 1])
            ->assertRedirect()
            ->assertSessionHas('status', "Jadwal {$exact->code} dikonfirmasi.");

        $exactFresh = $exact->fresh();
        $this->assertSame('terjadwal', $exactFresh->status->value);
        $this->assertSame(2, $exactFresh->version);
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'schedule.updated')
                ->where('entry_type', 'schedule')
                ->where('entry_id', $exact->id)
                ->count(),
        );

        $this->actingAs($admin)
            ->get('/perlu-ditinjau')
            ->assertInertia(function ($page) use ($exact) {
                $props = $page->toArray()['props'];
                $this->assertNotContains((int) $exact->id, array_map(static fn (array $row): int => (int) $row['id'], $props['rows']));
            });

        $tentative = Schedule::factory()->create([
            'client_id' => $client->id,
            'status' => 'menunggu_konfirmasi',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-25 09:00')),
            'window_end' => Wib::toUtc(Wib::parse('2026-12-25 12:00')),
            'time_exact' => false,
            'version' => 1,
        ]);

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/konfirmasi/schedule/{$tentative->id}", ['version' => 1])
            ->assertRedirect();

        $tentativeFresh = $tentative->fresh();
        $this->assertSame('tentatif', $tentativeFresh->status->value);
        $this->assertSame(2, $tentativeFresh->version);
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'schedule.updated')
                ->where('entry_type', 'schedule')
                ->where('entry_id', $tentative->id)
                ->count(),
        );
    }

    public function test_konfirmasi_dengan_versi_lama_menolak_perubahan_dan_tidak_menghasilkan_500(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu Sari');
        $schedule = $this->waitingSchedule($client);

        $response = $this->actingAs($admin)
            ->from('/perlu-ditinjau')
            ->post("/perlu-ditinjau/konfirmasi/schedule/{$schedule->id}", ['version' => 99]);

        $response->assertStatus(409);
        $response->assertSessionHasErrors('version');
        $this->assertStringContainsString('sudah berubah', (string) session('errors')->first('version'));
        $this->assertSame('menunggu_konfirmasi', $schedule->fresh()->status->value);
        $this->assertSame(1, $schedule->fresh()->version);
    }

    public function test_pesan_gagal_menampilkan_sisa_hari_dan_abaikan_menghapus_pesan_asli(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));

        $admin = $this->admin();
        $receivedAt = now('UTC')->subDays(25);
        $failed = $this->failedMessage('Pesan asli rahasia', [
            'message_id' => 702,
            'last_error' => 'header_tidak_valid',
            'received_at' => $receivedAt->format('Y-m-d H:i:sP'),
            'callback_data' => 'rahasia-callback',
        ]);

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=pesan_gagal')
            ->assertOk()
            ->assertInertia(function ($page) use ($failed) {
                $page->where('rows.0.message_id', $failed->id)
                    ->where('rows.0.remaining_days', 5)
                    ->where('rows.0.retention_days', 30)
                    ->where('rows.0.last_error', 'header_tidak_valid')
                    ->where('rows.0.can_replay', true);

                $encoded = json_encode($page->toArray()['props'], JSON_THROW_ON_ERROR);
                $this->assertStringNotContainsString('Pesan asli rahasia', $encoded);
                $this->assertStringNotContainsString('rahasia-callback', $encoded);
                $this->assertStringNotContainsString('raw_text', $encoded);
            });

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/pesan/{$failed->id}/abaikan", [])
            ->assertRedirect()
            ->assertSessionHas('status', 'Pesan diabaikan dan pesan aslinya dihapus.');

        $fresh = IncomingMessage::query()->findOrFail($failed->id);
        $this->assertSame('dilewati', $fresh->status->value);
        $this->assertNotNull($fresh->processed_at);
        $this->assertNull($fresh->raw_text);
        $this->assertNull($fresh->callback_data);
        $this->assertSame(
            1,
            DB::table('audit_logs')->where('action', 'message.ignored')->where('entry_id', $failed->id)->count(),
        );

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=pesan_gagal')
            ->assertInertia(function ($page) {
                $page->where('counts.pesan_gagal', 0)
                    ->where('counts.total', 0)
                    ->where('nav.reviewCount', 0);
                $this->assertCount(0, $page->toArray()['props']['rows']);
            });

        $schedulesBefore = Schedule::withTrashed()->count();
        $expensesBefore = Expense::withTrashed()->count();

        $this->actingAs($admin)
            ->from('/perlu-ditinjau?tab=pesan_gagal')
            ->post("/perlu-ditinjau/pesan/{$failed->id}/proses-ulang", [])
            ->assertRedirect('/perlu-ditinjau?tab=pesan_gagal')
            ->assertSessionHas('error', 'pesan asli sudah dihapus; ubah manual');

        $this->assertSame($schedulesBefore, Schedule::withTrashed()->count());
        $this->assertSame($expensesBefore, Expense::withTrashed()->count());
        $this->assertSame('dilewati', $fresh->fresh()->status->value);
        $this->assertNull($fresh->fresh()->raw_text);
    }

    public function test_pesan_gagal_tanpa_raw_text_menonaktifkan_proses_ulang_dengan_alasan(): void
    {
        $admin = $this->admin();
        $failed = $this->failedMessage('Pesan yang akan dihapus', [
            'message_id' => 703,
            'raw_text' => null,
        ]);

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=pesan_gagal')
            ->assertOk()
            ->assertInertia(function ($page) use ($failed) {
                $page->where('rows.0.message_id', $failed->id)
                    ->where('rows.0.can_replay', false);
                $this->assertNotNull($page->toArray()['props']['rows'][0]['disabled_reason']);
            });

        $this->actingAs($admin)
            ->from('/perlu-ditinjau?tab=pesan_gagal')
            ->post("/perlu-ditinjau/pesan/{$failed->id}/proses-ulang", [])
            ->assertRedirect('/perlu-ditinjau?tab=pesan_gagal')
            ->assertSessionHas('error');

        $this->assertSame('gagal', $failed->fresh()->status->value);
    }

    public function test_ubah_jadwal_belum_sepakat_mengisi_tanggal_dan_jam_serta_menghapus_entri_dengan_audit(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu Sari');
        $schedule = Schedule::factory()->belumSepakat()->create([
            'client_id' => $client->id,
            'status' => 'belum_sepakat',
            'version' => 1,
        ]);

        $this->actingAs($admin)
            ->put("/perlu-ditinjau/schedule/{$schedule->id}", [
                'version' => 1,
                'client_id' => $client->id,
                'job_type' => 'laptop_komputer',
                'date' => '2026-12-25',
                'start_time' => '10:00',
                'duration_min' => 60,
                'time_exact' => true,
                'location' => 'Jl. Melati No. 7',
                'problem' => 'Servis laptop',
                'status' => 'terjadwal',
                'reminder_enabled' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('status', "Jadwal {$schedule->code} diperbarui.");

        $fresh = $schedule->fresh();
        $this->assertSame('terjadwal', $fresh->status->value);
        $this->assertSame(2, $fresh->version);
        $this->assertSame('2026-12-25 03:00:00', $fresh->starts_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'schedule.updated')
                ->where('entry_type', 'schedule')
                ->where('entry_id', $schedule->id)
                ->count(),
        );

        $this->actingAs($admin)
            ->put("/perlu-ditinjau/schedule/{$schedule->id}", [
                'version' => 1,
                'client_id' => $client->id,
                'job_type' => 'laptop_komputer',
                'date' => '2026-12-26',
                'start_time' => '10:00',
                'duration_min' => 60,
                'time_exact' => true,
                'status' => 'terjadwal',
            ])
            ->assertStatus(409)
            ->assertSessionHasErrors('version');

        $this->assertSame(2, $schedule->fresh()->version);

        $deletable = $this->waitingSchedule($client);

        $this->actingAs($admin)
            ->delete("/perlu-ditinjau/schedule/{$deletable->id}", ['version' => 1])
            ->assertRedirect()
            ->assertSessionHas('status', "Jadwal {$deletable->code} dihapus.");

        $this->assertSoftDeleted('schedules', ['id' => $deletable->id]);
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'schedule.deleted')
                ->where('entry_type', 'schedule')
                ->where('entry_id', $deletable->id)
                ->count(),
        );

        $expense = $this->waitingExpense($client, $this->transportCategory());

        $this->actingAs($admin)
            ->delete("/perlu-ditinjau/expense/{$expense->id}", ['version' => 1])
            ->assertRedirect()
            ->assertSessionHas('status', "Pengeluaran {$expense->code} dihapus.");

        $this->assertSoftDeleted('expenses', ['id' => $expense->id]);
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'expense.deleted')
                ->where('entry_type', 'expense')
                ->where('entry_id', $expense->id)
                ->count(),
        );
    }

    public function test_k2_memakai_perbandingan_proses_ulang_dan_opsi_c_memberi_peringatan(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu Sari');
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'status' => 'terjadwal',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-25 10:00')),
            'time_exact' => true,
            'problem' => 'Masalah lama',
            'version' => 1,
        ]);

        $case = app(ConflictCaseService::class)->open(ConflictKind::K2, EntryType::Schedule, (int) $schedule->id, [
            'source' => 'replay',
            'entry_type' => 'schedule',
            'candidate_id' => (int) $schedule->id,
            'entry_version' => 1,
            'new' => ['jenis' => 'jadwal'],
            'changes' => ['problem' => 'Masalah baru'],
            'diff' => [
                'problem' => ['label' => 'Masalah', 'old' => 'Masalah lama', 'new' => 'Masalah baru'],
            ],
            'manually_edited_columns' => ['problem'],
            'payload_hash' => 'hash-uji',
            'parse_result_id' => null,
            'expires_at' => now('UTC')->addMinutes(30)->toIso8601String(),
        ]);

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=bentrok')
            ->assertOk()
            ->assertInertia(function ($page) use ($case) {
                $props = $page->toArray()['props'];
                $row = collect($props['rows'])->firstWhere('conflict_case_id', $case->id);

                $this->assertNotNull($row);
                $this->assertSame('K2', $row['kind']);
                $this->assertNotNull($row['comparison']['replay']);
                $this->assertSame('Masalah lama', $row['comparison']['replay']['diff']['problem']['old']);
                $this->assertSame('Masalah baru', $row['comparison']['replay']['diff']['problem']['new']);

                $optionC = collect($row['options'])->firstWhere('value', 'C');
                $this->assertNotNull($optionC);
                $this->assertNotNull($optionC['warning']);
                $this->assertStringContainsString('tidak disarankan', strtolower($optionC['warning']));

                $default = collect($row['options'])->firstWhere('is_default', true);
                $this->assertSame((string) Settings::get('conflict.K2'), $default['value']);
            });
    }

    public function test_admin_dapat_melihat_pratinjau_proses_ulang_pesan_gagal_dari_halaman_perlu_ditinjau(): void
    {
        $admin = $this->admin();
        $this->client('Bu X');
        $this->bindAi([
            self::RAW_SCHEDULE => $this->scheduleEntry(),
        ]);
        $failed = $this->failedMessage(self::RAW_SCHEDULE, ['message_id' => 704]);

        $response = $this->actingAs($admin)
            ->from('/perlu-ditinjau?tab=pesan_gagal')
            ->post("/perlu-ditinjau/pesan/{$failed->id}/proses-ulang", []);

        $response->assertRedirect('/perlu-ditinjau?tab=pesan_gagal');
        $response->assertSessionHas('status', 'Pratinjau proses ulang siap dikonfirmasi.');
        $payload = null;
        $response->assertSessionHas('replay_preview', function (mixed $value) use (&$payload): bool {
            $payload = $value;

            return is_array($value);
        });
        $this->assertIsArray($payload);
        $this->assertSame((int) $failed->id, $payload['pesan_masuk_id']);
        $this->assertSame('schedule', $payload['entry_type']);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('raw_text', $encoded);
        $this->assertStringNotContainsString(self::RAW_SCHEDULE, $encoded);
        $this->assertSame('gagal', $failed->fresh()->status->value);
    }

    public function test_konfirmasi_pengeluaran_menjadi_sudah_dibayar_dengan_audit_dan_versi_naik(): void
    {
        $admin = $this->admin();
        $client = $this->client('Bu Sari');
        $expense = $this->waitingExpense($client, $this->transportCategory());

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/konfirmasi/expense/{$expense->id}", ['version' => 1])
            ->assertRedirect()
            ->assertSessionHas('status', "Pengeluaran {$expense->code} dikonfirmasi.");

        $fresh = $expense->fresh();
        $this->assertSame('sudah_dibayar', $fresh->status->value);
        $this->assertNotNull($fresh->paid_on);
        $this->assertSame(2, $fresh->version);
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'expense.updated')
                ->where('entry_type', 'expense')
                ->where('entry_id', $expense->id)
                ->count(),
        );
    }

    public function test_non_admin_ditolak_dan_guest_diarahkan_ke_login(): void
    {
        config(['auth.admin.developer_allowed_in_testing' => false]);
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'dev@contoh.test',
            'role' => 'developer',
        ]);

        $client = $this->client('Bu Sari');
        $schedule = $this->waitingSchedule($client);
        $case = app(ConflictCaseService::class)->open(ConflictKind::K1, EntryType::Schedule, (int) $schedule->id, []);

        $this->get('/perlu-ditinjau')->assertRedirect(route('login'));
        $this->actingAs($developer)->get('/perlu-ditinjau')->assertForbidden();
        $this->actingAs($developer)
            ->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", ['option' => 'C'])
            ->assertForbidden();

        $this->assertNull($case->fresh()->resolved_at);
    }

    private function transportCategory(): ExpenseCategory
    {
        return ExpenseCategory::query()
            ->whereRaw('LOWER(name) = ?', ['transport'])
            ->firstOrFail();
    }

    private function waitingSchedule(Client $client): Schedule
    {
        return Schedule::factory()->create([
            'client_id' => $client->id,
            'status' => 'menunggu_konfirmasi',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-25 10:00')),
            'window_end' => null,
            'time_exact' => true,
            'version' => 1,
        ]);
    }

    private function waitingExpense(Client $client, ExpenseCategory $category): Expense
    {
        return Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'status' => 'menunggu_konfirmasi',
            'paid_on' => null,
            'amount' => 125_000,
            'spent_on' => '2026-12-24',
            'item_name' => 'Bensin',
            'version' => 1,
        ]);
    }
}
