<?php

namespace Tests\Feature\Web;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dapat_membuat_mengubah_dan_melihat_klien_dengan_props_eksplisit_dan_audit_diff(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/klien', [
                'type' => 'perorangan',
                'name' => '  Bu Sari  ',
                'address' => 'Jl. Melati 1',
                'notes' => 'Pelanggan lama',
                'default_due_days' => 7,
            ])
            ->assertRedirect();

        $client = Client::query()->firstOrFail();
        $this->assertSame('Bu Sari', $client->name);
        $this->assertNotNull($client->updated_at);

        $createAudit = DB::table('audit_logs')->where('entry_type', 'client')->where('entry_id', $client->id)->first();
        $this->assertNotNull($createAudit);
        $this->assertSame('create', $createAudit->action);
        $this->assertSame('admin@contoh.test', $createAudit->actor);
        $createChanges = json_decode($createAudit->changes, true);
        $this->assertSame('Bu Sari', $createChanges['after']['name']);

        $this->actingAs($admin)
            ->put("/klien/{$client->id}", [
                'type' => 'perorangan',
                'name' => 'Bu Sari Dewi',
                'address' => 'Jl. Melati 1',
                'notes' => 'Pelanggan lama',
                'default_due_days' => 14,
            ])
            ->assertRedirect(route('clients.show', $client));

        $updateAudit = DB::table('audit_logs')
            ->where('entry_type', 'client')
            ->where('entry_id', $client->id)
            ->where('action', 'update')
            ->first();
        $this->assertNotNull($updateAudit);
        $updateChanges = json_decode($updateAudit->changes, true);
        $this->assertSame('Bu Sari', $updateChanges['name']['old']);
        $this->assertSame('Bu Sari Dewi', $updateChanges['name']['new']);
        $this->assertSame(7, $updateChanges['default_due_days']['old']);
        $this->assertSame(14, $updateChanges['default_due_days']['new']);
        $this->assertArrayNotHasKey('address', $updateChanges);

        $response = $this->actingAs($admin)->get("/klien/{$client->id}");
        $response->assertOk();
        $response->assertInertia(function ($page) {
            $page->component('Clients/Show');
            $props = $page->toArray()['props'];

            $this->assertSame('Bu Sari Dewi', $props['client']['name']);
            $this->assertSame(
                ['id', 'type', 'name', 'address', 'notes', 'default_due_days', 'archived_at', 'merged_into'],
                array_keys($props['client']),
            );
            $this->assertTrue($props['canDelete']);
            $this->assertSame([], $props['documents']);
            $this->assertSame([], $props['receivables']);
            $this->assertArrayHasKey('contacts', $props);
            $this->assertArrayHasKey('availableContacts', $props);
            $this->assertArrayHasKey('schedules', $props);
        });

        $this->actingAs($admin)
            ->get('/klien')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Clients/Index');
                $props = $page->toArray()['props'];
                $this->assertSame(['search', 'type', 'status'], array_keys($props['filters']));
                $this->assertSame('aktif', $props['filters']['status']);
                $this->assertCount(1, $props['clients']['data']);
                $this->assertSame(
                    ['id', 'type', 'name', 'address', 'default_due_days', 'archived_at', 'updated_at', 'contact_summary', 'contact_count', 'merged_into'],
                    array_keys($props['clients']['data'][0]),
                );
            });

        $this->actingAs($admin)->get('/klien/baru')->assertOk()->assertInertia(fn ($page) => $page->component('Clients/Form')->where('client', null));
        $this->actingAs($admin)->get("/klien/{$client->id}/ubah")->assertOk()->assertInertia(fn ($page) => $page->component('Clients/Form')->where('client.name', 'Bu Sari Dewi'));
    }

    public function test_klien_dengan_jadwal_tidak_dapat_dihapus_permanen_hanya_diarsipkan(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klien Berjadwal']);
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);

        $this->actingAs($admin)
            ->get("/klien/{$client->id}")
            ->assertInertia(fn ($page) => $page->where('canDelete', false));

        $this->actingAs($admin)
            ->delete("/klien/{$client->id}")
            ->assertRedirect(route('clients.show', $client));

        $client->refresh();
        $this->assertNotNull($client->archived_at);
        $this->assertDatabaseHas('clients', ['id' => $client->id]);
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id]);

        $audit = DB::table('audit_logs')
            ->where('entry_type', 'client')
            ->where('entry_id', $client->id)
            ->where('action', 'archive')
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode($audit->changes, true);
        $this->assertNull($changes['archived_at']['old']);
        $this->assertNotNull($changes['archived_at']['new']);

        $softDeletedClient = Client::factory()->create();
        $softSchedule = Schedule::factory()->create(['client_id' => $softDeletedClient->id]);
        $softSchedule->delete();

        $this->actingAs($admin)->delete("/klien/{$softDeletedClient->id}");
        $this->assertNotNull($softDeletedClient->fresh()->archived_at);
        $this->assertDatabaseHas('clients', ['id' => $softDeletedClient->id]);
    }

    public function test_klien_tanpa_riwayat_dapat_dihapus_permanen(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create();

        $this->actingAs($admin)
            ->delete("/klien/{$client->id}")
            ->assertRedirect(route('clients.index'));

        $this->assertDatabaseMissing('clients', ['id' => $client->id]);
        $audit = DB::table('audit_logs')->where('entry_type', 'client')->where('entry_id', $client->id)->where('action', 'delete')->first();
        $this->assertNotNull($audit);
        $this->assertSame('delete', $audit->action);
    }

    public function test_kontak_bersama_dua_klien_dan_pencarian_alias_menemukan_keduanya(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $clientA = Client::factory()->create(['name' => 'Keluarga A']);
        $clientB = Client::factory()->create(['name' => 'Keluarga B']);

        $this->actingAs($admin)
            ->post('/kontak', [
                'name' => 'Ibu Sari',
                'phone' => '081234567890',
                'notes' => 'Kontak utama',
                'client_id' => $clientA->id,
            ])
            ->assertRedirect(route('clients.show', $clientA));

        $contact = Contact::query()->firstOrFail();
        $this->assertTrue($clientA->contacts()->whereKey($contact->id)->exists());

        $this->actingAs($admin)
            ->post("/klien/{$clientB->id}/kontak/{$contact->id}")
            ->assertRedirect(route('clients.show', $clientB));
        $this->assertTrue($clientB->contacts()->whereKey($contact->id)->exists());

        $this->actingAs($admin)
            ->from("/kontak/{$contact->id}/ubah")
            ->post("/kontak/{$contact->id}/alias", ['alias' => 'Bu X'])
            ->assertRedirect("/kontak/{$contact->id}/ubah");

        foreach (['Bu X', 'Ibu Sari', '081234567890'] as $term) {
            $response = $this->actingAs($admin)->get('/klien?search='.urlencode($term));
            $response->assertOk();
            $response->assertInertia(function ($page) use ($clientA, $clientB) {
                $ids = collect($page->toArray()['props']['clients']['data'])->pluck('id')->all();
                $this->assertContains($clientA->id, $ids);
                $this->assertContains($clientB->id, $ids);
            });
        }

        foreach ([$clientA, $clientB] as $client) {
            $response = $this->actingAs($admin)->get("/klien/{$client->id}");
            $response->assertInertia(function ($page) use ($contact, $clientA, $clientB) {
                $props = $page->toArray()['props'];
                $found = collect($props['contacts'])->firstWhere('id', $contact->id);
                $this->assertNotNull($found);
                $this->assertSame('Bu X', $found['aliases'][0]['alias']);
                $this->assertEqualsCanonicalizing(
                    [$clientA->id, $clientB->id],
                    array_column($found['clients'], 'id'),
                );
            });
        }

        $this->actingAs($admin)
            ->delete("/klien/{$clientA->id}/kontak/{$contact->id}")
            ->assertRedirect(route('clients.show', $clientA));

        $this->assertDatabaseHas('contacts', ['id' => $contact->id]);
        $this->assertFalse($clientA->contacts()->whereKey($contact->id)->exists());
        $this->assertTrue($clientB->contacts()->whereKey($contact->id)->exists());
    }

    public function test_audit_kontak_menyamarkan_nomor_telepon_dan_mencatat_diff(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/kontak', [
            'name' => 'Pak Budi',
            'phone' => '081234567890',
        ]);

        $contact = Contact::query()->firstOrFail();
        $create = DB::table('audit_logs')->where('entry_type', 'contact')->where('entry_id', $contact->id)->where('action', 'create')->first();
        $this->assertNotNull($create);
        $this->assertStringNotContainsString('081234567890', $create->changes);
        $this->assertStringContainsString('****7890', $create->changes);

        $this->actingAs($admin)->put("/kontak/{$contact->id}", [
            'name' => 'Pak Budi Santoso',
            'phone' => '081299998888',
            'notes' => 'Rumah kedua',
        ]);

        $update = DB::table('audit_logs')->where('entry_type', 'contact')->where('entry_id', $contact->id)->where('action', 'update')->first();
        $this->assertNotNull($update);
        $changes = json_decode($update->changes, true);
        $this->assertSame('Pak Budi', $changes['name']['old']);
        $this->assertSame('Pak Budi Santoso', $changes['name']['new']);
        $this->assertSame('****7890', $changes['phone']['old']);
        $this->assertSame('****8888', $changes['phone']['new']);

        foreach (DB::table('audit_logs')->pluck('changes') as $json) {
            $this->assertStringNotContainsString('081234567890', $json);
            $this->assertStringNotContainsString('081299998888', $json);
        }
    }

    public function test_arsip_dan_klien_tergabung_disembunyikan_dari_daftar_default(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $active = Client::factory()->create(['name' => 'Aktif', 'type' => 'perorangan']);
        $archived = Client::factory()->create(['name' => 'Arsip', 'archived_at' => now('UTC')]);
        $merged = Client::factory()->create(['name' => 'Tergabung', 'merged_into_id' => $active->id]);
        $instansi = Client::factory()->create(['name' => 'Instansi Aktif', 'type' => 'instansi']);

        $ids = function (string $query) use ($admin): array {
            $ids = [];
            $response = $this->actingAs($admin)->get('/klien'.$query);
            $response->assertOk();
            $response->assertInertia(function ($page) use (&$ids) {
                $ids = collect($page->toArray()['props']['clients']['data'])->pluck('id')->all();
            });

            return $ids;
        };

        $defaultIds = $ids('');
        $this->assertEqualsCanonicalizing([$active->id, $instansi->id], $defaultIds);

        $this->assertEqualsCanonicalizing([$archived->id], $ids('?status=arsip'));
        $this->assertEqualsCanonicalizing([$active->id, $archived->id, $merged->id, $instansi->id], $ids('?status=semua'));
        $this->assertEqualsCanonicalizing([$instansi->id], $ids('?type=instansi'));

        $this->actingAs($admin)
            ->get("/klien/{$merged->id}")
            ->assertInertia(fn ($page) => $page->where('client.merged_into.id', $active->id)->where('client.merged_into.name', 'Aktif'));

        $this->actingAs($admin)
            ->post("/klien/{$active->id}/arsipkan")
            ->assertRedirect(route('clients.show', $active));
        $this->assertNotNull($active->fresh()->archived_at);
        $this->assertDatabaseHas('audit_logs', ['entry_type' => 'client', 'entry_id' => $active->id, 'action' => 'archive']);
    }

    public function test_validasi_klien_kontak_dan_alias(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klien Uji']);

        $this->actingAs($admin)
            ->from('/klien/baru')
            ->post('/klien', [
                'type' => 'badan',
                'name' => '',
                'default_due_days' => 366,
            ])
            ->assertSessionHasErrors(['type', 'name', 'default_due_days']);

        $this->actingAs($admin)
            ->from("/klien/{$client->id}/ubah")
            ->put("/klien/{$client->id}", [
                'type' => 'perorangan',
                'name' => 'Nama',
                'default_due_days' => -1,
            ])
            ->assertSessionHasErrors(['default_due_days']);

        $this->assertDatabaseCount('clients', 1);
        $this->assertSame('Klien Uji', $client->fresh()->name);

        $this->actingAs($admin)
            ->from('/kontak/baru')
            ->post('/kontak', ['name' => ''])
            ->assertSessionHasErrors(['name']);
        $this->assertDatabaseCount('contacts', 0);

        $this->actingAs($admin)->post('/kontak', ['name' => 'Kontak Uji']);
        $contact = Contact::query()->firstOrFail();
        $this->actingAs($admin)->from("/kontak/{$contact->id}/ubah")->post("/kontak/{$contact->id}/alias", ['alias' => 'Bu X']);
        $this->actingAs($admin)
            ->from("/kontak/{$contact->id}/ubah")
            ->post("/kontak/{$contact->id}/alias", ['alias' => 'bu x'])
            ->assertSessionHasErrors(['alias']);
        $this->assertSame(1, $contact->aliases()->count());
    }

    public function test_tamu_dan_pengguna_bukan_admin_tidak_dapat_mengakses_atau_mengubah_data_klien(): void
    {
        $client = Client::factory()->create(['name' => 'Klien Uji']);
        $contact = Contact::query()->create(['name' => 'Kontak Uji']);

        $this->get('/klien')->assertRedirect(route('login'));
        $this->post('/klien', ['type' => 'perorangan', 'name' => 'Tamu'])->assertRedirect(route('login'));
        $this->put("/klien/{$client->id}", ['type' => 'perorangan', 'name' => 'Tamu'])->assertRedirect(route('login'));
        $this->delete("/klien/{$client->id}")->assertRedirect(route('login'));
        $this->assertDatabaseCount('clients', 1);
        $this->assertSame('Klien Uji', $client->fresh()->name);

        $developer = User::query()->create([
            'name' => 'Developer',
            'email' => 'dev@contoh.test',
            'role' => 'developer',
        ]);

        $this->actingAs($developer)->get('/klien')->assertStatus(403);
        $this->actingAs($developer)->post('/klien', ['type' => 'perorangan', 'name' => 'Developer'])->assertStatus(403);
        $this->actingAs($developer)->put("/klien/{$client->id}", ['type' => 'perorangan', 'name' => 'Diubah'])->assertStatus(403);
        $this->actingAs($developer)->post('/kontak', ['name' => 'Kontak Developer'])->assertStatus(403);
        $this->actingAs($developer)->post("/klien/{$client->id}/kontak/{$contact->id}")->assertStatus(403);

        $this->assertDatabaseCount('clients', 1);
        $this->assertSame('Klien Uji', $client->fresh()->name);
        $this->assertDatabaseCount('contacts', 1);
        $this->assertDatabaseCount('client_contact', 0);
    }

    public function test_riwayat_pekerjaan_menampilkan_jadwal_dibatalkan_dan_soft_deleted(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create();

        Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-101',
            'status' => 'dibatalkan',
        ]);
        $deleted = Schedule::factory()->create([
            'client_id' => $client->id,
            'code' => 'J-102',
            'status' => 'selesai',
        ]);
        $deleted->delete();

        $response = $this->actingAs($admin)->get("/klien/{$client->id}");
        $response->assertInertia(function ($page) {
            $props = $page->toArray()['props'];
            $schedules = collect($props['schedules'])->keyBy('code');

            $this->assertSame('Dibatalkan', $schedules['J-101']['status_label']);
            $this->assertNull($schedules['J-101']['deleted_at']);
            $this->assertSame('Selesai', $schedules['J-102']['status_label']);
            $this->assertNotNull($schedules['J-102']['deleted_at']);
        });
    }

    public function test_hapus_kontak_tidak_menghapus_jadwal_yang_merujuknya(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create();
        $contact = Contact::query()->create(['name' => 'Kontak Riwayat', 'phone' => '081200001111']);
        $client->contacts()->attach($contact->id);
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'contact_id' => $contact->id,
        ]);

        $this->actingAs($admin)
            ->delete("/kontak/{$contact->id}")
            ->assertRedirect(route('clients.index'));

        $this->assertDatabaseMissing('contacts', ['id' => $contact->id]);
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'contact_id' => null]);

        $audit = DB::table('audit_logs')->where('entry_type', 'contact')->where('entry_id', $contact->id)->where('action', 'delete')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('081200001111', $audit->changes);
    }

    public function test_form_kontak_dapat_dibuka_dan_diperbarui(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klien Form']);
        $contact = Contact::query()->create(['name' => 'Kontak Form']);
        $contact->clients()->attach($client->id);

        $this->actingAs($admin)
            ->get('/kontak/baru?client_id='.$client->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Contacts/Form')->where('contact', null)->where('clientContext.id', $client->id));

        $this->actingAs($admin)
            ->get("/kontak/{$contact->id}/ubah")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Contacts/Form')->where('contact.name', 'Kontak Form')->where('contact.clients.0.name', 'Klien Form'));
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
