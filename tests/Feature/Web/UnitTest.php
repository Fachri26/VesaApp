<?php

namespace Tests\Feature\Web;

use App\Enums\UnitStatus;
use App\Models\Client;
use App\Models\Schedule;
use App\Models\Unit;
use App\Models\User;
use App\Services\Units\UnitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class UnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_melihat_papan_unit_dengan_filter_pencarian_dan_props_eksplisit(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $other = Client::factory()->create(['name' => 'Pak Budi']);
        $service = app(UnitService::class);

        $diterima = $service->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $diagnosa = $service->create(['client_id' => $other->id], 'admin@contoh.test', 'admin');
        $service->transition($diagnosa, UnitStatus::Diagnosa, 1, 'admin@contoh.test', 'admin');
        $service->updateChecklist(
            $diagnosa,
            ['bawaan' => ['unit'], 'kurang' => ['tas'], 'lebih' => ['kabel']],
            2,
            'admin@contoh.test',
            'admin',
        );

        $this->actingAs($admin)
            ->get('/unit')
            ->assertOk()
            ->assertInertia(function ($page) use ($diterima, $diagnosa) {
                $page->component('Units/Index')
                    ->where('filters.status', 'semua')
                    ->where('filters.search', '')
                    ->where('counts.semua', 2)
                    ->where('counts.diterima', 1)
                    ->where('counts.diagnosa', 1)
                    ->where('counts.diambil', 0);

                $props = $page->toArray()['props'];
                $this->assertCount(2, $props['units']);
                $this->assertSame([
                    'id',
                    'code',
                    'client_id',
                    'client_name',
                    'schedule_id',
                    'schedule_code',
                    'status',
                    'status_label',
                    'kurang_count',
                    'lebih_count',
                    'collected_at',
                    'version',
                    'updated_at',
                    'created_at',
                ], array_keys($props['units'][0]));
                $this->assertSame(
                    ['value', 'label'],
                    array_keys($props['statuses'][0]),
                );
                $this->assertSame(
                    ['diterima', 'diagnosa', 'menunggu_persetujuan', 'dikerjakan', 'selesai', 'diambil'],
                    array_column($props['statuses'], 'value'),
                );

                $byCode = collect($props['units'])->keyBy('code');
                $this->assertSame('Bu Sari', $byCode[$diterima->code]['client_name']);
                $this->assertSame(1, $byCode[$diagnosa->code]['kurang_count']);
                $this->assertSame(1, $byCode[$diagnosa->code]['lebih_count']);
            });

        $this->actingAs($admin)
            ->get('/unit?status=diagnosa&search=Pak')
            ->assertOk()
            ->assertInertia(function ($page) use ($diagnosa) {
                $props = $page->toArray()['props'];
                $this->assertSame('diagnosa', $props['filters']['status']);
                $this->assertSame('Pak', $props['filters']['search']);
                $this->assertCount(1, $props['units']);
                $this->assertSame($diagnosa->code, $props['units'][0]['code']);
            });
    }

    public function test_admin_dapat_mencatat_unit_dari_jadwal_dan_redirect_ke_detail(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Bu Sari']);
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $otherSchedule = Schedule::factory()->create(['client_id' => Client::factory()->create()->id]);

        $this->actingAs($admin)
            ->get('/unit/baru?client_id='.$client->id.'&schedule_id='.$schedule->id)
            ->assertOk()
            ->assertInertia(function ($page) use ($client, $schedule) {
                $page->component('Units/Create')
                    ->where('defaults.client_id', $client->id)
                    ->where('defaults.schedule_id', $schedule->id)
                    ->where('checklistDefault', [
                        'bawaan' => ['unit'],
                        'kurang' => [],
                        'lebih' => [],
                    ]);
            });

        $this->actingAs($admin)
            ->post('/unit', [
                'client_id' => $client->id,
                'schedule_id' => $otherSchedule->id,
            ])
            ->assertSessionHasErrors('schedule_id');

        $response = $this->actingAs($admin)->post('/unit', [
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ]);

        $unit = Unit::query()->firstOrFail();
        $response->assertRedirect(route('units.show', $unit));
        $response->assertSessionHas('status');
        $this->assertMatchesRegularExpression('/^U-\d+$/', $unit->code);
        $this->assertSame($client->id, $unit->client_id);
        $this->assertSame($schedule->id, $unit->schedule_id);
        $this->assertSame('diterima', $unit->status->value);
        $this->assertSame(['unit'], $unit->checklist['bawaan']);
        $this->assertSame([], $unit->checklist['kurang']);
        $this->assertSame([], $unit->checklist['lebih']);

        $this->actingAs($admin)
            ->get("/unit/{$unit->id}")
            ->assertOk()
            ->assertInertia(function ($page) use ($unit) {
                $page->component('Units/Show')
                    ->where('unit.id', $unit->id)
                    ->where('unit.code', $unit->code)
                    ->where('unit.status', 'diterima')
                    ->where('nextStatus.value', 'diagnosa')
                    ->where('statusLinkAvailable', true)
                    ->where('portalTokens', [])
                    ->where('notes', [])
                    ->where('statusLogs', []);

                $props = $page->toArray()['props'];
                $this->assertSame([
                    'id',
                    'code',
                    'client',
                    'schedule',
                    'checklist',
                    'status',
                    'status_label',
                    'collected_at',
                    'version',
                    'created_at',
                    'updated_at',
                ], array_keys($props['unit']));
            });
    }

    public function test_admin_dapat_menambah_catatan_kondisi_internal_dan_klien(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $unit = $this->makeUnit();

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/catatan", ['body' => 'Dicek adaptor'])
            ->assertRedirect(route('units.show', $unit));

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/catatan", [
                'body' => 'Unit siap diambil',
                'client_visible' => true,
            ])
            ->assertRedirect(route('units.show', $unit));

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/catatan", ['body' => ''])
            ->assertSessionHasErrors('body');

        $this->actingAs($admin)
            ->get("/unit/{$unit->id}")
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertCount(2, $props['notes']);
                $this->assertSame([
                    'id',
                    'body',
                    'client_visible',
                    'author',
                    'created_at',
                ], array_keys($props['notes'][0]));
                $this->assertSame('Dicek adaptor', $props['notes'][0]['body']);
                $this->assertFalse($props['notes'][0]['client_visible']);
                $this->assertSame('admin@contoh.test', $props['notes'][0]['author']);
                $this->assertTrue($props['notes'][1]['client_visible']);
            });
    }

    public function test_checklist_diperbarui_dan_versi_basi_ditolak_409(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $unit = $this->makeUnit();

        $checklist = [
            'bawaan' => ['unit'],
            'kurang' => ['tas'],
            'lebih' => ['kabel'],
        ];

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/checklist", [
                'checklist' => $checklist,
                'version' => 1,
            ])
            ->assertRedirect(route('units.show', $unit));

        $unit->refresh();
        $this->assertSame($checklist['bawaan'], $unit->checklist['bawaan']);
        $this->assertSame($checklist['kurang'], $unit->checklist['kurang']);
        $this->assertSame($checklist['lebih'], $unit->checklist['lebih']);
        $this->assertSame(2, $unit->version);

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/checklist", [
                'checklist' => [
                    'bawaan' => ['unit'],
                    'kurang' => ['tas', 'remote'],
                    'lebih' => [],
                ],
                'version' => 1,
            ])
            ->assertStatus(409)
            ->assertSessionHasErrors('version');

        $unit->refresh();
        $this->assertSame(['tas'], $unit->checklist['kurang']);
        $this->assertSame(2, $unit->version);

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/checklist", [
                'checklist' => ['bawaan' => ['unit'], 'kurang' => ['tas'], 'lebih' => ['Tas']],
                'version' => 2,
            ])
            ->assertStatus(422)
            ->assertSessionHasErrors('checklist');

        $unit->refresh();
        $this->assertSame(['kabel'], $unit->checklist['lebih']);
        $this->assertSame(2, $unit->version);

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/checklist", [
                'checklist' => ['bawaan' => ['unit', 'charger'], 'kurang' => [], 'lebih' => []],
                'version' => 2,
            ])
            ->assertStatus(422)
            ->assertSessionHasErrors('checklist');
    }

    public function test_transisi_status_berantai_mencatat_persetujuan_dan_menolak_lompatan_serta_versi_basi(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $unit = $this->makeUnit();

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", ['status' => 'diagnosa', 'version' => 1])
            ->assertRedirect(route('units.show', $unit));
        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", ['status' => 'menunggu_persetujuan', 'version' => 2])
            ->assertRedirect(route('units.show', $unit));

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", [
                'status' => 'dikerjakan',
                'version' => 2,
            ])
            ->assertStatus(409)
            ->assertSessionHasErrors('version');

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", [
                'status' => 'dikerjakan',
                'version' => 3,
                'approved_amount' => 350000,
                'channel' => 'whatsapp',
                'evidence' => 'Setuju via chat',
            ])
            ->assertRedirect(route('units.show', $unit));

        $unit->refresh();
        $this->assertSame('dikerjakan', $unit->status->value);
        $this->assertSame(4, $unit->version);
        $this->assertDatabaseHas('unit_status_logs', [
            'unit_id' => $unit->id,
            'status' => 'dikerjakan',
            'approved_amount' => 350000,
            'channel' => 'whatsapp',
            'actor' => 'admin@contoh.test',
        ]);

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", ['status' => 'diambil', 'version' => 4])
            ->assertStatus(422)
            ->assertSessionHasErrors('status');

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", ['status' => 'selesai', 'version' => 4])
            ->assertRedirect(route('units.show', $unit));
        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", ['status' => 'diambil', 'version' => 5])
            ->assertRedirect(route('units.show', $unit));

        $unit->refresh();
        $this->assertSame('diambil', $unit->status->value);
        $this->assertNotNull($unit->collected_at);
        $this->assertSame(6, $unit->version);
        $this->assertSame(5, $unit->statusLogs()->count());

        $this->actingAs($admin)
            ->get("/unit/{$unit->id}")
            ->assertInertia(fn ($page) => $page
                ->where('nextStatus', null)
                ->where('unit.status', 'diambil'));

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/transisi", ['status' => 'selesai', 'version' => 6])
            ->assertStatus(422)
            ->assertSessionHasErrors('status');
    }

    public function test_persetujuan_biaya_dicatat_dan_duplikat_dalam_lima_menit_ditolak(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $unit = $this->makeUnit();

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/persetujuan", [
                'approved_amount' => 350000,
                'channel' => 'whatsapp',
                'evidence' => 'Chat klien',
            ])
            ->assertRedirect(route('units.show', $unit));

        $this->assertDatabaseHas('unit_status_logs', [
            'unit_id' => $unit->id,
            'status' => 'diterima',
            'approved_amount' => 350000,
            'channel' => 'whatsapp',
            'actor' => 'admin@contoh.test',
        ]);

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/persetujuan", [
                'approved_amount' => 350000,
                'channel' => 'whatsapp',
            ])
            ->assertStatus(422)
            ->assertSessionHasErrors('approved_amount');

        $this->actingAs($admin)
            ->post("/unit/{$unit->id}/persetujuan", [
                'approved_amount' => 350000,
            ])
            ->assertSessionHasErrors('channel');
    }

    public function test_non_admin_dan_tamu_ditolak_di_semua_route_unit(): void
    {
        $this->withoutVite();
        $unit = $this->makeUnit();
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);

        $requests = [
            ['get', '/unit', []],
            ['get', '/unit/baru', []],
            ['post', '/unit', ['client_id' => $unit->client_id]],
            ['get', "/unit/{$unit->id}", []],
            ['post', "/unit/{$unit->id}/catatan", ['body' => 'Catatan']],
            ['post', "/unit/{$unit->id}/checklist", ['checklist' => [], 'version' => 1]],
            ['post', "/unit/{$unit->id}/transisi", ['status' => 'diagnosa', 'version' => 1]],
            ['post', "/unit/{$unit->id}/persetujuan", ['approved_amount' => 1000, 'channel' => 'whatsapp']],
        ];

        foreach ($requests as [$method, $uri, $payload]) {
            $this->actingAs($developer)->{$method}($uri, $payload)->assertForbidden();
        }

        auth()->logout();

        foreach ($requests as [$method, $uri, $payload]) {
            $this->{$method}($uri, $payload)->assertRedirect(route('login'));
        }

        $this->assertDatabaseCount('unit_notes', 0);
        $this->assertDatabaseCount('unit_status_logs', 0);
    }

    public function test_tidak_ada_route_unggah_berkas_di_bawah_unit_dan_props_tanpa_kunci_terlarang(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $unit = $this->makeUnit();

        $unitRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'unit'))
            ->map(fn ($route) => $route->uri())
            ->values()
            ->all();

        $this->assertNotEmpty($unitRoutes);

        foreach ($unitRoutes as $uri) {
            $this->assertDoesNotMatchRegularExpression(
                '/unggah|upload|foto|berkas|media|file|gambar/i',
                $uri,
            );
        }

        $forbidden = [
            'password',
            'remember_token',
            'token',
            'secret',
            'api_key',
            'cost',
            'margin',
            'snapshots',
            'raw_text',
            'masked_text',
        ];

        foreach (['/unit', "/unit/{$unit->id}"] as $uri) {
            $response = $this->actingAs($admin)->get($uri);
            $response->assertOk();

            $response->assertInertia(function ($page) use ($forbidden) {
                $props = $page->toArray()['props'];

                foreach ($forbidden as $key) {
                    $this->assertArrayNotHasKey($key, $props);
                    $this->assertArrayNotHasKey($key, $props['auth']);
                    $this->assertArrayNotHasKey($key, $props['auth']['user']);
                }
            });

            $html = (string) $response->getContent();

            foreach ($forbidden as $key) {
                $this->assertStringNotContainsString('"'.$key.'"', $html);
            }
        }
    }

    private function makeUnit(): Unit
    {
        $client = Client::factory()->create(['name' => 'Bu Sari']);

        return app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }
}
