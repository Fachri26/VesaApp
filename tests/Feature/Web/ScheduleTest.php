<?php

namespace Tests\Feature\Web;

use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\Contact;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Bot\ScheduleReplyFormatter;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Parser\Decision\Question;
use App\Services\Schedules\ConflictDetector;
use App\Services\Schedules\ScheduleWriter;
use App\Services\Settings\Settings;
use App\Services\Telegram\ConfirmationService;
use App\Support\Wib;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET LOCAL TIME ZONE 'UTC'");
    }

    public function test_halaman_jadwal_memakai_props_eksplisit_dan_menyembunyikan_dibatalkan_default(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Bu Sari', 'address' => 'Jl. Melati 1']);
        $active = Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-12',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
            'location' => null,
        ]);
        $cancelled = Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-13',
            'status' => 'dibatalkan',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 13:00')),
        ]);

        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-17')
            ->assertOk()
            ->assertInertia(function ($page) use ($active) {
                $page->component('Schedules/Index');
                $props = $page->toArray()['props'];

                $this->assertSame(
                    ['view', 'date', 'show_cancelled', 'selected', 'view_explicit'],
                    array_keys($props['filters']),
                );
                $this->assertSame('minggu', $props['filters']['view']);
                $this->assertFalse($props['filters']['view_explicit']);
                $this->assertCount(1, $props['schedules']);
                $this->assertSame($active->id, $props['schedules'][0]['id']);
                $this->assertSame(
                    [
                        'id',
                        'code',
                        'client_id',
                        'client_name',
                        'client_address',
                        'contact_id',
                        'contact_name',
                        'contact_phone',
                        'job_type',
                        'job_type_label',
                        'starts_at',
                        'window_end',
                        'duration_min',
                        'time_exact',
                        'location',
                        'problem',
                        'status',
                        'status_label',
                        'completed_on',
                        'version',
                        'reminder_enabled',
                        'deleted_at',
                        'is_cancelled',
                        'conflict_ids',
                        'maps_url',
                        'whatsapp_message',
                        'history',
                        'portal_tokens',
                    ],
                    array_keys($props['schedules'][0]),
                );
                $this->assertSame([], $props['schedules'][0]['portal_tokens']);

                $serialized = json_encode($props, JSON_THROW_ON_ERROR);
                foreach (['raw_text', 'masked_text', 'password', 'remember_token', 'api_key', 'parse_result_id'] as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $serialized);
                }
            });

        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-17&show_cancelled=1')
            ->assertOk()
            ->assertInertia(function ($page) use ($cancelled) {
                $props = $page->toArray()['props'];
                $ids = array_column($props['schedules'], 'id');

                $this->assertContains($cancelled->id, $ids);
                $this->assertCount(2, $props['schedules']);
                $this->assertTrue($props['filters']['show_cancelled']);
            });
    }

    public function test_admin_dapat_membuat_jadwal_lewat_entry_writer_dengan_kode_versi_dan_audit(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['address' => 'Jl. Melati 1']);

        $response = $this->actingAs($admin)->post('/jadwal', [
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'date' => '2026-12-17',
            'start_time' => '10:00',
            'duration_min' => 90,
            'time_exact' => true,
            'location' => '',
            'problem' => 'Servis laptop',
            'status' => 'terjadwal',
            'reminder_enabled' => true,
        ]);

        $response->assertRedirect();
        $schedule = Schedule::query()->firstOrFail();

        $this->assertMatchesRegularExpression('/^J-\d+$/', $schedule->code);
        $this->assertSame(1, $schedule->version);
        $this->assertSame('terjadwal', $schedule->status->value);
        $this->assertSame(90, $schedule->duration_min);
        $this->assertTrue($schedule->time_exact);
        $this->assertNull($schedule->location);
        $this->assertSame('2026-12-17 03:00:00', $schedule->starts_at->setTimezone('UTC')->format('Y-m-d H:i:s'));

        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'schedule',
            'entry_id' => $schedule->id,
            'version' => 1,
            'source' => 'admin',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entry_type' => 'schedule',
            'entry_id' => $schedule->id,
            'action' => 'schedule.created',
            'actor' => 'admin@contoh.test',
        ]);
    }

    public function test_tentatif_mengisi_jendela_waktu_dari_pengaturan(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create();

        $this->actingAs($admin)
            ->post('/jadwal', [
                'client_id' => $client->id,
                'job_type' => 'cctv',
                'date' => '2026-12-18',
                'start_time' => '08:00',
                'duration_min' => 60,
                'time_exact' => true,
                'window' => 'siang',
                'status' => 'tentatif',
                'reminder_enabled' => true,
            ])
            ->assertRedirect();

        $schedule = Schedule::query()->firstOrFail();
        $this->assertSame('tentatif', $schedule->status->value);
        $this->assertFalse($schedule->time_exact);
        $this->assertSame('2026-12-18 04:00:00', $schedule->starts_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-18 08:00:00', $schedule->window_end->setTimezone('UTC')->format('Y-m-d H:i:s'));
    }

    public function test_k4_a_menyimpan_jadwal_bentrok_dengan_peringatan_web_dan_balasan_bot(): void
    {
        $this->withoutVite();
        Settings::set('conflict.K4', 'A');
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $first = Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-21',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);

        $response = $this->actingAs($admin)->post('/jadwal', $this->payload($client, [
            'date' => '2026-12-17',
            'start_time' => '10:30',
            'duration_min' => 60,
            'status' => 'terjadwal',
            'time_exact' => true,
        ]));

        $response->assertRedirect();
        $response->assertSessionHas('warning', fn (string $warning): bool => str_contains($warning, 'bentrok') && str_contains($warning, 'J-21'));

        $this->assertSame(2, Schedule::query()->count());
        $second = Schedule::query()->whereKeyNot($first->id)->firstOrFail();

        $reply = app(ScheduleReplyFormatter::class)->format($second->fresh(['client']));
        $this->assertStringContainsString('Peringatan', $reply['text']);
        $this->assertStringContainsString('J-21', $reply['text']);
    }

    public function test_k4_c_menolak_jadwal_bentrok_sampai_dikonfirmasi(): void
    {
        $this->withoutVite();
        Settings::set('conflict.K4', 'C');
        $admin = $this->admin();
        $client = Client::factory()->create();
        Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-31',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
        ]);

        $payload = $this->payload($client, [
            'date' => '2026-12-17',
            'start_time' => '10:30',
            'duration_min' => 60,
            'status' => 'terjadwal',
            'time_exact' => true,
        ]);

        $this->actingAs($admin)->post('/jadwal', $payload)->assertStatus(409);
        $this->assertSame(1, Schedule::query()->count());

        $this->actingAs($admin)
            ->post('/jadwal', array_merge($payload, ['confirm_overlap' => 1]))
            ->assertRedirect();

        $this->assertSame(2, Schedule::query()->count());
    }

    public function test_update_dengan_versi_lama_menghasilkan_409_dan_tidak_mengubah_data(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'duration_min' => 60,
            'time_exact' => true,
            'status' => 'terjadwal',
            'location' => 'Lokasi Lama',
            'version' => 1,
        ]);

        DB::table('schedules')->where('id', $schedule->id)->update([
            'version' => 2,
            'location' => 'Lokasi Baru',
        ]);

        $response = $this->actingAs($admin)->put("/jadwal/{$schedule->id}", $this->payload($client, [
            'version' => 1,
            'date' => '2026-12-17',
            'start_time' => '10:00',
            'duration_min' => 60,
            'status' => 'terjadwal',
            'time_exact' => true,
            'location' => 'Lokasi Lama',
        ]));

        $response->assertStatus(409);
        $response->assertSessionHasErrors('version');

        $fresh = Schedule::query()->findOrFail($schedule->id);
        $this->assertSame(2, $fresh->version);
        $this->assertSame('Lokasi Baru', $fresh->location);
    }

    public function test_update_berhasil_menaikkan_versi_dan_menyimpan_riwayat(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create();

        $this->actingAs($admin)
            ->post('/jadwal', $this->payload($client, [
                'date' => '2026-12-17',
                'start_time' => '10:00',
                'duration_min' => 60,
                'status' => 'terjadwal',
                'time_exact' => true,
                'location' => 'Jl. Lama 1',
            ]))
            ->assertRedirect();

        $schedule = Schedule::query()->firstOrFail();
        $this->assertSame(1, $schedule->version);

        $this->actingAs($admin)
            ->put("/jadwal/{$schedule->id}", $this->payload($client, [
                'version' => 1,
                'date' => '2026-12-17',
                'start_time' => '11:00',
                'duration_min' => 45,
                'status' => 'terjadwal',
                'time_exact' => true,
                'location' => 'Jl. Baru 2',
            ]))
            ->assertRedirect();

        $fresh = Schedule::query()->findOrFail($schedule->id);
        $this->assertSame(2, $fresh->version);
        $this->assertSame(45, $fresh->duration_min);
        $this->assertSame('Jl. Baru 2', $fresh->location);
        $this->assertSame('2026-12-17 04:00:00', $fresh->starts_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->count());
    }

    public function test_tandai_selesai_mengisi_status_dan_completed_on_tanggal_wib(): void
    {
        $admin = $this->admin();
        $schedule = Schedule::factory()->create([
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'status' => 'terjadwal',
            'version' => 1,
        ]);

        $this->actingAs($admin)
            ->post("/jadwal/{$schedule->id}/selesai", ['version' => 1])
            ->assertRedirect();

        $fresh = Schedule::query()->findOrFail($schedule->id);
        $this->assertSame('selesai', $fresh->status->value);
        $this->assertSame(Wib::today()->toDateString(), $fresh->completed_on?->toDateString());
        $this->assertSame(2, $fresh->version);
    }

    public function test_batalkan_mengisi_status_dan_deleted_at_lalu_disembunyikan_default(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $schedule = Schedule::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'status' => 'terjadwal',
            'version' => 1,
        ]);

        $this->actingAs($admin)
            ->post("/jadwal/{$schedule->id}/batalkan", [
                'version' => 1,
                'reason' => 'Klien meminta jadwal ulang.',
            ])
            ->assertRedirect();

        $fresh = Schedule::withTrashed()->findOrFail($schedule->id);
        $this->assertSame('dibatalkan', $fresh->status->value);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertSame(2, $fresh->version);

        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-17')
            ->assertInertia(fn ($page) => $page->where('schedules', []));
    }

    public function test_maps_hanya_ada_bila_lokasi_atau_alamat_klien_terisi_dan_teks_salin_lengkap(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Bu Sari', 'address' => 'Jl. Melati No. 7']);
        Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-12',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'duration_min' => 60,
            'time_exact' => true,
            'location' => null,
            'job_type' => 'laptop_komputer',
            'status' => 'terjadwal',
        ]);

        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-17')
            ->assertInertia(function ($page) {
                $row = $page->toArray()['props']['schedules'][0];

                $this->assertSame(
                    'https://www.google.com/maps/search/?api=1&query='.rawurlencode('Jl. Melati No. 7'),
                    $row['maps_url'],
                );
                $this->assertStringContainsString('J-12', $row['whatsapp_message']);
                $this->assertStringContainsString('Kamis, 17 Desember 2026', $row['whatsapp_message']);
                $this->assertStringContainsString('10.00 WIB', $row['whatsapp_message']);
                $this->assertStringContainsString('Laptop/komputer', $row['whatsapp_message']);
                $this->assertStringContainsString('Jl. Melati No. 7', $row['whatsapp_message']);
            });

        $clientWithoutAddress = Client::factory()->create(['name' => 'Pak Tanpa Alamat', 'address' => null]);
        $withoutLocation = Schedule::factory()->create([
            'client_id' => $clientWithoutAddress->id,
            'code' => 'J-14',
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-18 09:00')),
            'location' => null,
            'status' => 'terjadwal',
        ]);

        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-18')
            ->assertInertia(function ($page) use ($withoutLocation) {
                $row = collect($page->toArray()['props']['schedules'])
                    ->firstWhere('id', $withoutLocation->id);

                $this->assertNotNull($row);
                $this->assertNull($row['maps_url']);
            });
    }

    public function test_form_hanya_menawarkan_klien_aktif_dan_kontak_milik_klien(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $active = Client::factory()->create(['name' => 'Klien Aktif']);
        $archived = Client::factory()->create(['name' => 'Klien Arsip', 'archived_at' => now()]);
        $merged = Client::factory()->create(['name' => 'Klien Gabung', 'merged_into_id' => $active->id]);
        $other = Client::factory()->create(['name' => 'Klien Lain']);
        $contact = Contact::factory()->create(['name' => 'Kontak Aktif']);
        $otherContact = Contact::factory()->create(['name' => 'Kontak Lain']);
        $active->contacts()->attach($contact->id);
        $other->contacts()->attach($otherContact->id);

        $this->actingAs($admin)
            ->get('/jadwal/baru?date=2026-12-17&start_time=13:30')
            ->assertOk()
            ->assertInertia(function ($page) use ($active, $archived, $merged) {
                $page->component('Schedules/ScheduleForm');
                $props = $page->toArray()['props'];
                $ids = array_column($props['clients'], 'id');

                $this->assertContains($active->id, $ids);
                $this->assertNotContains($archived->id, $ids);
                $this->assertNotContains($merged->id, $ids);
                $this->assertSame('2026-12-17', $props['defaults']['date']);
                $this->assertSame('13:30', $props['defaults']['start_time']);
                $this->assertSame(60, $props['defaults']['duration_min']);
            });

        $payload = $this->payload($archived, [
            'date' => '2026-12-17',
            'start_time' => '10:00',
            'duration_min' => 60,
            'status' => 'terjadwal',
            'time_exact' => true,
        ]);
        $this->actingAs($admin)->post('/jadwal', $payload)->assertSessionHasErrors('client_id');

        $this->actingAs($admin)
            ->post('/jadwal', array_merge($payload, ['client_id' => $active->id, 'contact_id' => $otherContact->id]))
            ->assertSessionHasErrors('contact_id');

        $this->actingAs($admin)
            ->post('/jadwal', array_merge($payload, ['client_id' => $active->id, 'contact_id' => $contact->id]))
            ->assertRedirect();

        $this->assertSame($contact->id, Schedule::query()->firstOrFail()->contact_id);
    }

    public function test_non_admin_ditolak_dan_peta_bentrok_dihitung_dari_jadwal_aktif(): void
    {
        $this->withoutVite();
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);
        $client = Client::factory()->create();

        $this->actingAs($developer)->get('/jadwal')->assertForbidden();
        $this->actingAs($developer)->get('/jadwal/baru')->assertForbidden();
        $this->actingAs($developer)->post('/jadwal', $this->payload($client, [
            'date' => '2026-12-17',
            'start_time' => '10:00',
            'duration_min' => 60,
            'status' => 'terjadwal',
            'time_exact' => true,
        ]))->assertForbidden();

        $first = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'duration_min' => 60,
            'status' => 'terjadwal',
        ]);
        $second = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:30')),
            'duration_min' => 60,
            'status' => 'terjadwal',
        ]);
        $cancelled = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-17 10:15')),
            'duration_min' => 60,
            'status' => 'dibatalkan',
        ]);

        $detector = app(ConflictDetector::class);
        $this->assertSame([$second->id], $detector->conflictMap(collect([$first, $second]))[$first->id]);
        $this->assertSame([], $detector->conflictMap(collect([$first, $cancelled]))[$first->id]);

        $admin = $this->admin();
        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-17')
            ->assertInertia(function ($page) use ($first, $second) {
                $rows = collect($page->toArray()['props']['schedules'])->keyBy('id');

                $this->assertSame([$second->id], $rows[$first->id]['conflict_ids']);
                $this->assertSame([$first->id], $rows[$second->id]['conflict_ids']);
            });
    }

    public function test_bot_k4_c_menolak_jadwal_bentrok_lalu_tetap_simpan_setelah_konfirmasi(): void
    {
        Queue::fake();
        Settings::set('conflict.K4', 'C');
        $client = Client::factory()->create(['name' => 'Bu Sari', 'address' => 'Jl. Melati 1']);
        $firstParse = $this->parseResultForBot();

        $first = app(ScheduleWriter::class)->createFromBot(
            EntryDraft::fromArray($this->botEntry($client, '2026-12-17 03:00:00')),
            'terjadwal',
            'bot',
            $firstParse,
            '1001',
        );
        $this->assertSame(1, Schedule::query()->count());

        $source = $this->incomingForBot(['raw_text' => 'Jadwal kedua']);
        $secondParse = $this->parseResultForBot($source->id);
        $confirmation = app(ConfirmationService::class)->open(
            1001,
            1001,
            $source->id,
            $secondParse,
            $this->botDecision($client, '2026-12-17 03:30:00'),
            500,
        );

        $approve = $this->incomingForBot([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-k4-1',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($approve->id);

        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));

        $conflictMessage = $this->outboundPayloadForBot("confirm:{$confirmation->id}:edit");
        $this->assertStringContainsString('bentrok', $conflictMessage['text']);
        $this->assertStringContainsString('Jadwal belum disimpan', $conflictMessage['text']);
        $confirmButton = $conflictMessage['buttons'][0][0] ?? null;
        $this->assertSame('Tetap simpan', $confirmButton['text'] ?? null);

        $nextId = DB::table('pending_confirmations')
            ->where('id', '!=', $confirmation->id)
            ->where('state', 'menunggu')
            ->value('id');
        $this->assertNotNull($nextId);
        $this->assertSame("c:{$nextId}:ya", $confirmButton['callback_data'] ?? null);

        $confirm = $this->incomingForBot([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$nextId}:ya",
            'callback_query_id' => 'cbq-k4-2',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($confirm->id);

        $this->assertSame(2, Schedule::query()->count());
        $saved = Schedule::query()->where('parse_result_id', $secondParse)->firstOrFail();
        $this->assertSame('terjadwal', $saved->status->value);
        $this->assertNotSame($first->id, $saved->id);
        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $nextId)->value('state'));

        $savedReply = $this->outboundPayloadForBot("confirm:{$nextId}:edit");
        $this->assertStringContainsString('Jadwal tersimpan', $savedReply['text']);
        $this->assertStringContainsString('Peringatan: jadwal bentrok', $savedReply['text']);
    }

    public function test_bot_k4_b_menanyakan_pilihan_sebelum_menyimpan_dan_batal_tidak_menyimpan(): void
    {
        Queue::fake();
        Settings::set('conflict.K4', 'B');
        $client = Client::factory()->create(['name' => 'Bu Sari', 'address' => 'Jl. Melati 1']);

        app(ScheduleWriter::class)->createFromBot(
            EntryDraft::fromArray($this->botEntry($client, '2026-12-17 03:00:00')),
            'terjadwal',
            'bot',
            $this->parseResultForBot(),
            '1001',
        );

        $source = $this->incomingForBot(['raw_text' => 'Jadwal kedua']);
        $confirmation = app(ConfirmationService::class)->open(
            1001,
            1001,
            $source->id,
            $this->parseResultForBot($source->id),
            $this->botDecision($client, '2026-12-17 03:30:00'),
            510,
        );

        $approve = $this->incomingForBot([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 510,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-k4-b1',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($approve->id);

        $this->assertSame(1, Schedule::query()->count());

        $conflictMessage = $this->outboundPayloadForBot("confirm:{$confirmation->id}:edit");
        $this->assertStringContainsString('bentrok', $conflictMessage['text']);
        $confirmButton = $conflictMessage['buttons'][0][0] ?? null;
        $cancelButton = $conflictMessage['buttons'][0][1] ?? null;
        $this->assertSame('Pertahankan jadwal baru', $confirmButton['text'] ?? null);
        $this->assertSame('Batalkan', $cancelButton['text'] ?? null);

        $nextId = DB::table('pending_confirmations')
            ->where('id', '!=', $confirmation->id)
            ->where('state', 'menunggu')
            ->value('id');
        $this->assertNotNull($nextId);
        $this->assertSame("c:{$nextId}:batal", $cancelButton['callback_data'] ?? null);

        $reject = $this->incomingForBot([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 510,
            'callback_data' => "c:{$nextId}:batal",
            'callback_query_id' => 'cbq-k4-b2',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($reject->id);

        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame('ditolak', DB::table('pending_confirmations')->where('id', $nextId)->value('state'));
    }

    public function test_bot_k4_c_tidak_menahan_entri_sistem_menunggu_konfirmasi(): void
    {
        Settings::set('conflict.K4', 'C');
        $client = Client::factory()->create(['name' => 'Bu Sari', 'address' => 'Jl. Melati 1']);

        app(ScheduleWriter::class)->createFromBot(
            EntryDraft::fromArray($this->botEntry($client, '2026-12-17 03:00:00')),
            'terjadwal',
            'bot',
            $this->parseResultForBot(),
            '1001',
        );

        $pending = app(ScheduleWriter::class)->createFromBot(
            EntryDraft::fromArray($this->botEntry($client, '2026-12-17 03:30:00')),
            'menunggu_konfirmasi',
            'system',
            $this->parseResultForBot(),
        );

        $this->assertSame('menunggu_konfirmasi', $pending->status->value);
        $this->assertSame(2, Schedule::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Client $client, array $overrides = []): array
    {
        return array_merge([
            'client_id' => $client->id,
            'job_type' => 'laptop_komputer',
            'date' => '2026-12-17',
            'start_time' => '10:00',
            'duration_min' => 60,
            'time_exact' => true,
            'window' => 'pagi',
            'location' => '',
            'problem' => '',
            'status' => 'terjadwal',
            'reminder_enabled' => true,
        ], $overrides);
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function botEntry(Client $client, string $startsAt): array
    {
        return [
            'jenis' => 'jadwal',
            'client_id' => $client->id,
            'contact_id' => null,
            'job_type' => 'laptop_komputer',
            'starts_at' => $startsAt,
            'window_end' => null,
            'duration_min' => 60,
            'time_exact' => true,
            'tentative' => false,
            'location' => null,
            'problem' => 'Servis laptop',
            'status' => 'terjadwal',
            'tanggal_lengkap_wib' => 'Kamis, 17 Desember 2026',
        ];
    }

    private function botDecision(Client $client, string $startsAt): Decision
    {
        return new Decision(
            Decision::OUTCOME_TANYA,
            $this->botEntry($client, $startsAt),
            [
                new Question('tanggal', 'Konfirmasi jadwal Kamis, 17 Desember 2026 pukul 10.30 WIB?', [
                    ['text' => 'Ya, simpan', 'callback_data' => 'c:0:ya'],
                    ['text' => 'Batal', 'callback_data' => 'c:0:batal'],
                ], 2),
            ],
            ['tanpa_header'],
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function incomingForBot(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (910000 + $sequence);
        $sequence++;

        $id = DB::table('pesan_masuk')->insertGetId(array_merge([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 10,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => 'Halo',
            'content_hash' => null,
            'status' => 'selesai',
            'attempts' => 0,
            'available_at' => now(),
            'received_at' => now(),
        ], $overrides));

        return IncomingMessage::query()->findOrFail($id);
    }

    private function parseResultForBot(?int $messageId = null): int
    {
        if ($messageId === null) {
            $messageId = $this->incomingForBot(['raw_text' => 'Jadwal pertama'])->id;
        }

        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now(),
        ]);
    }

    private function runCallback(int $messageId): void
    {
        (new ProcessCallbackQuery($messageId))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function outboundPayloadForBot(string $key): array
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', $key)->first();
        $this->assertNotNull($row, "Outbound {$key} tidak ditemukan.");

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    }
}
