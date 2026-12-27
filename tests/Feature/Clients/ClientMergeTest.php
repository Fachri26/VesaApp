<?php

namespace Tests\Feature\Clients;

use App\Exceptions\Clients\InvalidMergeException;
use App\Models\Client;
use App\Models\ConflictCase;
use App\Models\Contact;
use App\Models\ContactAlias;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Clients\ClientMergeService;
use App\Services\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClientMergeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_pratinjau_dan_merge_memindahkan_entri_yang_boleh_dan_menahan_dokumen_terkunci(): void
    {
        $admin = $this->admin();
        $primary = Client::factory()->perorangan()->create(['name' => 'Bu Sari']);
        $duplicate = Client::factory()->perorangan()->create(['name' => 'Sari Dewi']);

        $sharedContact = Contact::factory()->create(['name' => 'Budi']);
        $primary->contacts()->attach($sharedContact);
        $duplicate->contacts()->attach($sharedContact);

        $newContact = Contact::factory()->create(['name' => 'Rina']);
        $duplicate->contacts()->attach($newContact);
        $alias = ContactAlias::query()->create(['contact_id' => $newContact->id, 'alias' => 'Bu Rina']);

        $unrelatedContact = Contact::factory()->create(['name' => 'Kontak Lain']);

        $scheduleA = Schedule::factory()->create(['client_id' => $duplicate->id]);
        $scheduleB = Schedule::factory()->create(['client_id' => $duplicate->id]);
        $scheduleB->delete();

        $freeExpense = Expense::factory()->create(['client_id' => $duplicate->id, 'amount' => 50_000]);

        $draftInvoice = $this->draftInvoice($duplicate, $unrelatedContact->id, 'Draft duplikat');
        $sentInvoice = $this->draftInvoice($duplicate, null, 'Invoice terkirim');
        $item = DocumentItem::factory()->create([
            'document_id' => $sentInvoice->id,
            'unit_price' => 100_000,
            'qty' => 1,
            'position' => 0,
        ]);
        $sentNumber = $this->finalize($sentInvoice);
        $heldExpense = Expense::factory()->create([
            'client_id' => $duplicate->id,
            'document_item_id' => $item->id,
            'amount' => 75_000,
        ]);

        $this->actingAs($admin)
            ->get("/klien/{$primary->id}/gabung?duplikat={$duplicate->id}")
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($primary, $duplicate, $scheduleA, $scheduleB, $freeExpense, $draftInvoice, $sentInvoice, $heldExpense, $newContact): void {
                $page->component('Clients/Merge')
                    ->where('primary.id', $primary->id)
                    ->where('duplicate.id', $duplicate->id)
                    ->where('preview.counts.schedules', 2)
                    ->where('preview.counts.expenses', 1)
                    ->where('preview.counts.documents', 1)
                    ->where('preview.counts.contacts', 1)
                    ->where('preview.counts.held_expenses', 1)
                    ->where('preview.counts.held_documents', 1)
                    ->where('preview.rejected_by_k5', false);

                $props = $page->toArray()['props'];
                $scheduleIds = array_column($props['preview']['schedules'], 'id');
                sort($scheduleIds);
                $expectedSchedules = [$scheduleA->id, $scheduleB->id];
                sort($expectedSchedules);
                $this->assertSame($expectedSchedules, $scheduleIds);
                $this->assertSame([$freeExpense->id], array_column($props['preview']['expenses'], 'id'));
                $this->assertSame([$draftInvoice->id], array_column($props['preview']['documents'], 'id'));
                $this->assertSame([$newContact->id], array_column($props['preview']['contacts'], 'id'));
                $this->assertSame([$heldExpense->id], array_column($props['preview']['held_expenses'], 'id'));
                $this->assertSame([$sentInvoice->id], array_column($props['preview']['held_documents'], 'id'));
                $this->assertSame('Terkirim', $props['preview']['held_documents'][0]['status']);
            });

        $this->actingAs($admin)
            ->post("/klien/{$primary->id}/gabung", ['duplicate_id' => $duplicate->id])
            ->assertRedirect(route('clients.show', $primary))
            ->assertSessionHas('status', 'Klien duplikat berhasil digabungkan.');

        $scheduleA->refresh();
        $scheduleB->refresh();
        $this->assertSame($primary->id, $scheduleA->client_id);
        $this->assertSame($primary->id, $scheduleB->client_id);
        $this->assertSame(2, $scheduleA->version);
        $this->assertSame(2, $scheduleB->version);
        $this->assertNotNull($scheduleB->deleted_at);

        $freeExpense->refresh();
        $heldExpense->refresh();
        $this->assertSame($primary->id, $freeExpense->client_id);
        $this->assertSame(2, $freeExpense->version);
        $this->assertSame($duplicate->id, $heldExpense->client_id);
        $this->assertSame(1, $heldExpense->version);

        $draftInvoice->refresh();
        $sentInvoice->refresh();
        $this->assertSame($primary->id, $draftInvoice->client_id);
        $this->assertNull($draftInvoice->contact_id);
        $this->assertSame(2, $draftInvoice->version);
        $this->assertSame($duplicate->id, $sentInvoice->client_id);
        $this->assertSame($sentNumber, $sentInvoice->number);
        $this->assertSame(2, $sentInvoice->version);

        $this->assertSame(1, DocumentItem::query()->where('document_id', $sentInvoice->id)->count());
        $this->assertSame($sentInvoice->id, DocumentItem::query()->findOrFail($item->id)->document_id);

        $duplicate->refresh();
        $this->assertSame($primary->id, $duplicate->merged_into_id);
        $this->assertNotNull($duplicate->archived_at);
        $this->assertDatabaseHas('clients', ['id' => $duplicate->id]);

        $this->assertSame(1, DB::table('client_contact')->where('client_id', $primary->id)->where('contact_id', $sharedContact->id)->count());
        $this->assertSame(1, DB::table('client_contact')->where('client_id', $primary->id)->where('contact_id', $newContact->id)->count());
        $this->assertDatabaseHas('contact_aliases', ['id' => $alias->id, 'contact_id' => $newContact->id, 'alias' => 'Bu Rina']);

        $this->assertDatabaseHas('entry_versions', ['entry_type' => 'schedule', 'entry_id' => $scheduleA->id, 'version' => 2, 'source' => 'admin']);
        $this->assertDatabaseHas('entry_versions', ['entry_type' => 'expense', 'entry_id' => $freeExpense->id, 'version' => 2, 'source' => 'admin']);
        $this->assertDatabaseHas('entry_versions', ['entry_type' => 'document', 'entry_id' => $draftInvoice->id, 'version' => 2, 'source' => 'admin']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'schedule.updated', 'entry_type' => 'schedule', 'entry_id' => $scheduleA->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'expense.updated', 'entry_type' => 'expense', 'entry_id' => $freeExpense->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.updated', 'entry_type' => 'document', 'entry_id' => $draftInvoice->id]);
        $this->assertSame(0, DB::table('entry_versions')->where('entry_type', 'document')->where('entry_id', $sentInvoice->id)->where('version', 3)->count());

        $mergeLogs = DB::table('audit_logs')->where('action', 'clients_merged')->get();
        $this->assertCount(1, $mergeLogs);
        $log = $mergeLogs->first();
        $this->assertSame($admin->email, $log->actor);
        $this->assertSame('client', $log->entry_type);
        $this->assertSame($primary->id, (int) $log->entry_id);

        $changes = json_decode((string) $log->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($primary->id, $changes['primary_id']);
        $this->assertSame($duplicate->id, $changes['duplicate_id']);
        $this->assertSame(2, $changes['counts']['schedules']);
        $this->assertSame(1, $changes['counts']['expenses']);
        $this->assertSame(1, $changes['counts']['documents']);
        $this->assertSame(1, $changes['counts']['contacts']);

        $movedScheduleIds = $changes['moved']['schedules'];
        sort($movedScheduleIds);
        $expectedMovedSchedules = [$scheduleA->id, $scheduleB->id];
        sort($expectedMovedSchedules);
        $this->assertSame($expectedMovedSchedules, $movedScheduleIds);
        $this->assertSame([$freeExpense->id], $changes['moved']['expenses']);
        $this->assertSame([$draftInvoice->id], $changes['moved']['documents']);
        $this->assertSame([$newContact->id], $changes['moved']['contacts']);
        $this->assertSame([$heldExpense->id], $changes['held']['expenses']);
        $this->assertSame([$sentInvoice->id], $changes['held']['documents']);
    }

    public function test_halaman_klien_utama_menampilkan_riwayat_gabungan_dan_pemilih_mengecualikan_duplikat(): void
    {
        $admin = $this->admin();
        $primary = Client::factory()->perorangan()->create(['name' => 'Bu Sari']);
        $duplicate = Client::factory()->perorangan()->create(['name' => 'Sari Dewi']);

        $sentInvoice = $this->draftInvoice($duplicate, null, 'Invoice terkirim duplikat', 250_000);
        DocumentItem::factory()->create([
            'document_id' => $sentInvoice->id,
            'unit_price' => 250_000,
            'qty' => 1,
            'position' => 0,
        ]);
        $this->finalize($sentInvoice);

        $schedule = Schedule::factory()->create(['client_id' => $duplicate->id]);

        $this->actingAs($admin)
            ->post("/klien/{$primary->id}/gabung", ['duplicate_id' => $duplicate->id])
            ->assertRedirect(route('clients.show', $primary));

        $this->actingAs($admin)
            ->get("/klien/{$primary->id}")
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($sentInvoice, $duplicate, $schedule): void {
                $page->component('Clients/Show');

                $props = $page->toArray()['props'];
                $documentIds = array_column($props['documents'], 'id');
                $this->assertContains($sentInvoice->id, $documentIds);
                $row = collect($props['documents'])->firstWhere('id', $sentInvoice->id);
                $this->assertSame($duplicate->id, $row['client_id']);
                $this->assertSame('Sari Dewi', $row['client_name']);
                $this->assertSame('Terkirim', $row['status']);

                $receivable = collect($props['receivables'])->firstWhere('document_id', $sentInvoice->id);
                $this->assertNotNull($receivable);
                $this->assertSame('250000', $receivable['total']);
                $this->assertSame('0', $receivable['paid']);
                $this->assertSame('250000', $receivable['remaining']);
                $this->assertSame('Sari Dewi', $receivable['client_name']);

                $this->assertContains($schedule->id, array_column($props['schedules'], 'id'));
            });

        $this->actingAs($admin)
            ->get('/pengeluaran/baru')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($primary, $duplicate): void {
                $page->component('Expenses/Form');
                $ids = array_column($page->toArray()['props']['clients'], 'id');
                $this->assertContains($primary->id, $ids);
                $this->assertNotContains($duplicate->id, $ids);
            });

        $this->actingAs($admin)
            ->get('/dokumen/baru?type=invoice')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($primary, $duplicate): void {
                $page->component('Documents/Form');
                $ids = array_column($page->toArray()['props']['clients'], 'id');
                $this->assertContains($primary->id, $ids);
                $this->assertNotContains($duplicate->id, $ids);
            });

        $this->actingAs($admin)
            ->get('/klien?status=aktif')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($primary, $duplicate): void {
                $page->component('Clients/Index');
                $ids = array_column($page->toArray()['props']['clients']['data'], 'id');
                $this->assertContains($primary->id, $ids);
                $this->assertNotContains($duplicate->id, $ids);
            });

        $this->actingAs($admin)
            ->get("/klien/{$primary->id}/gabung")
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($duplicate): void {
                $page->component('Clients/Merge');
                $ids = array_column($page->toArray()['props']['candidates'], 'id');
                $this->assertNotContains($duplicate->id, $ids);
            });
    }

    public function test_mark_suspect_membuka_kasus_k5_tanpa_memindahkan_data_dan_opsi_a_menyelesaikannya(): void
    {
        $admin = $this->admin();
        $primary = Client::factory()->perorangan()->create(['name' => 'Bu Sari']);
        $duplicate = Client::factory()->perorangan()->create(['name' => 'Sari Dewi']);
        $schedule = Schedule::factory()->create(['client_id' => $duplicate->id]);

        $this->actingAs($admin)
            ->post("/klien/{$primary->id}/gabung/tandai", ['duplicate_id' => $duplicate->id])
            ->assertRedirect()
            ->assertSessionHas('status', 'Pasangan klien ditandai untuk ditinjau (kasus K5).');

        $case = ConflictCase::query()->where('kind', 'K5')->firstOrFail();
        $this->assertSame('client', $case->entry_type->value);
        $this->assertSame($primary->id, (int) $case->entry_id);
        $this->assertNull($case->chosen_option);
        $this->assertNull($case->resolved_at);
        $this->assertSame(
            ['primary_id' => $primary->id, 'duplicate_id' => $duplicate->id],
            $case->proposed,
        );

        $this->assertSame($duplicate->id, $schedule->refresh()->client_id);
        $this->assertNull($duplicate->refresh()->merged_into_id);
        $this->assertNull($duplicate->archived_at);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'clients_merged')->count());

        $this->actingAs($admin)
            ->get("/klien/{$primary->id}/gabung?duplikat={$duplicate->id}")
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($case): void {
                $props = $page->toArray()['props'];
                $this->assertSame([$case->id], array_column($props['preview']['open_conflicts'], 'id'));
            });

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", ['option' => 'A', 'note' => 'Duplikat sama'])
            ->assertRedirect();

        $case->refresh();
        $this->assertSame('A', $case->chosen_option);
        $this->assertNotNull($case->resolved_at);
        $this->assertSame($admin->id, (int) $case->resolved_by);

        $this->assertSame($primary->id, $schedule->refresh()->client_id);
        $duplicate->refresh();
        $this->assertSame($primary->id, $duplicate->merged_into_id);
        $this->assertNotNull($duplicate->archived_at);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clients_merged')->count());
    }

    public function test_pengaturan_k5_opsi_c_menolak_merge_bila_kedua_punya_dokumen_terkirim(): void
    {
        $admin = $this->admin();
        $primary = Client::factory()->perorangan()->create(['name' => 'Bu Sari']);
        $duplicate = Client::factory()->perorangan()->create(['name' => 'Sari Dewi']);
        $schedule = Schedule::factory()->create(['client_id' => $duplicate->id]);

        $primaryInvoice = $this->draftInvoice($primary, null, 'Invoice utama');
        $this->finalize($primaryInvoice);
        $duplicateInvoice = $this->draftInvoice($duplicate, null, 'Invoice duplikat');
        $this->finalize($duplicateInvoice);

        Settings::set('conflict.K5', 'C', $admin->email);

        $this->actingAs($admin)
            ->get("/klien/{$primary->id}/gabung?duplikat={$duplicate->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Clients/Merge')->where('preview.rejected_by_k5', true));

        $this->actingAs($admin)
            ->post("/klien/{$primary->id}/gabung", ['duplicate_id' => $duplicate->id])
            ->assertRedirect()
            ->assertSessionHasErrors('merge');

        $this->assertSame($duplicate->id, $schedule->refresh()->client_id);
        $duplicate->refresh();
        $this->assertNull($duplicate->merged_into_id);
        $this->assertNull($duplicate->archived_at);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'clients_merged')->count());

        $this->expectException(InvalidMergeException::class);
        app(ClientMergeService::class)->merge($primary->id, $duplicate->id, $admin->email);
    }

    public function test_k5_opsi_c_tetap_mengizinkan_merge_bila_hanya_satu_pihak_punya_dokumen_terkirim(): void
    {
        $admin = $this->admin();
        $primary = Client::factory()->perorangan()->create(['name' => 'Bu Sari']);
        $duplicate = Client::factory()->perorangan()->create(['name' => 'Sari Dewi']);
        $schedule = Schedule::factory()->create(['client_id' => $duplicate->id]);

        $duplicateInvoice = $this->draftInvoice($duplicate, null, 'Invoice duplikat');
        $this->finalize($duplicateInvoice);

        Settings::set('conflict.K5', 'C', $admin->email);

        $result = app(ClientMergeService::class)->merge($primary->id, $duplicate->id, $admin->email);

        $this->assertSame([$schedule->id], $result->moved['schedules']);
        $this->assertSame([$duplicateInvoice->id], $result->held['documents']);
        $this->assertSame($primary->id, $schedule->refresh()->client_id);
        $this->assertSame($primary->id, $duplicate->refresh()->merged_into_id);
    }

    public function test_merge_ke_diri_sendiri_atau_klien_sudah_merge_ditolak_tanpa_perubahan(): void
    {
        $admin = $this->admin();
        $clientA = Client::factory()->perorangan()->create(['name' => 'A']);
        $clientB = Client::factory()->perorangan()->create(['name' => 'B']);
        $clientC = Client::factory()->perorangan()->create(['name' => 'C']);

        $this->actingAs($admin)
            ->post("/klien/{$clientA->id}/gabung", ['duplicate_id' => $clientA->id])
            ->assertRedirect()
            ->assertSessionHasErrors('duplicate_id');

        $this->assertSame(0, DB::table('audit_logs')->where('action', 'clients_merged')->count());

        $service = app(ClientMergeService::class);

        try {
            $service->merge($clientA->id, $clientA->id, $admin->email);
            $this->fail('Merge ke diri sendiri seharusnya ditolak.');
        } catch (InvalidMergeException) {
            $this->assertTrue(true);
        }

        $service->merge($clientA->id, $clientB->id, $admin->email);

        $this->actingAs($admin)
            ->post("/klien/{$clientC->id}/gabung", ['duplicate_id' => $clientB->id])
            ->assertRedirect()
            ->assertSessionHasErrors('merge');

        $this->assertSame($clientA->id, $clientB->refresh()->merged_into_id);
        $this->assertNull($clientC->refresh()->merged_into_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clients_merged')->count());

        try {
            $service->merge($clientB->id, $clientC->id, $admin->email);
            $this->fail('Klien utama yang sudah ter-merge seharusnya ditolak.');
        } catch (InvalidMergeException) {
            $this->assertTrue(true);
        }

        $service->merge($clientC->id, $clientA->id, $admin->email);

        try {
            $service->merge($clientC->id, $clientB->id, $admin->email);
            $this->fail('Klien duplikat yang sudah ter-merge seharusnya ditolak.');
        } catch (InvalidMergeException) {
            $this->assertTrue(true);
        }

        $this->assertNull($clientC->refresh()->merged_into_id);
        $this->assertSame($clientC->id, $clientA->refresh()->merged_into_id);
        $this->assertSame($clientA->id, $clientB->refresh()->merged_into_id);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'clients_merged')->count());

        $this->assertSame([$clientC->id, $clientA->id, $clientB->id], $service->historyClientIds($clientB));
        $this->assertSame([$clientC->id, $clientA->id, $clientB->id], $service->historyClientIds($clientC));
    }

    public function test_pengguna_non_admin_ditolak_403_pada_preview_store_dan_mark(): void
    {
        $primary = Client::factory()->perorangan()->create(['name' => 'A']);
        $duplicate = Client::factory()->perorangan()->create(['name' => 'B']);
        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);

        $this->actingAs($developer)->get("/klien/{$primary->id}/gabung?duplikat={$duplicate->id}")->assertForbidden();
        $this->actingAs($developer)->post("/klien/{$primary->id}/gabung", ['duplicate_id' => $duplicate->id])->assertForbidden();
        $this->actingAs($developer)->post("/klien/{$primary->id}/gabung/tandai", ['duplicate_id' => $duplicate->id])->assertForbidden();

        $this->assertNull($duplicate->refresh()->merged_into_id);
        $this->assertSame(0, ConflictCase::query()->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'clients_merged')->count());
    }

    private function draftInvoice(Client $client, ?int $contactId, string $subject, int $total = 100_000): Document
    {
        return Document::factory()->create([
            'client_id' => $client->id,
            'contact_id' => $contactId,
            'type' => 'invoice',
            'number' => null,
            'status' => 'Draft',
            'subject' => $subject,
            'issued_on' => '2026-12-25',
            'due_on' => '2027-01-01',
            'work_completed_on' => '2026-12-24',
            'total' => $total,
        ]);
    }

    private function finalize(Document $document): string
    {
        return DB::transaction(function () use ($document): string {
            $number = (string) DB::selectOne(
                'SELECT public.fn_document_allocate_number(?, ?) AS number',
                [$document->id, 'admin@contoh.test'],
            )->number;

            DB::select(
                'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)',
                [$document->id, $number, json_encode(['snapshot' => true], JSON_THROW_ON_ERROR), null, 'admin@contoh.test'],
            );

            return $number;
        });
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
