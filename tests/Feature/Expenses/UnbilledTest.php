<?php

namespace Tests\Feature\Expenses;

use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class UnbilledTest extends TestCase
{
    use InteractsWithPayments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        $this->bindRenderer();
    }

    public function test_dua_pengeluaran_belum_ditagihkan_dipilih_dan_dijadikan_draft_invoice(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);
        $transport = ExpenseCategory::factory()->create(['name' => 'transport']);

        $first = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 250000,
            'item_name' => 'RAM 8GB',
            'supplier' => 'Toko Sinar Jaya',
            'spent_on' => '2026-12-20',
        ]);
        $second = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 150000,
            'item_name' => 'SSD 512GB',
            'supplier' => 'Toko Sinar Jaya',
            'spent_on' => '2026-12-21',
        ]);
        $otherCategory = Expense::factory()->create([
            'category_id' => $transport->id,
            'client_id' => $client->id,
            'amount' => 75000,
            'item_name' => 'Ongkos kirim',
            'spent_on' => '2026-12-20',
        ]);

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan&selected[]='.$first->id.'&selected[]='.$second->id.'&selected[]='.$otherCategory->id)
            ->assertOk()
            ->assertInertia(function ($page) use ($first, $second): void {
                $props = $page->toArray()['props'];

                $this->assertSame('400000', $props['selection']['total']);
                $this->assertSame(2, $props['selection']['count']);
                $this->assertEqualsCanonicalizing(
                    [$first->id, $second->id],
                    $props['selection']['ids'],
                );
                $this->assertCount(2, $props['expenses']['data']);
                $this->assertSame('400000', $props['total']);
            });

        $target = route('documents.create', [
            'type' => 'invoice',
            'from_expenses' => [$first->id, $second->id],
        ]);

        $this->actingAs($admin)
            ->post('/pengeluaran/tagihkan', [
                'type' => 'invoice',
                'expense_ids' => [$first->id, $second->id],
            ])
            ->assertRedirect($target);

        $this->assertSame(0, Document::query()->count());
        $this->assertNull($first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->get($target)
            ->assertOk()
            ->assertInertia(function ($page) use ($client, $first, $second): void {
                $page->component('Documents/Form');
                $props = $page->toArray()['props'];

                $this->assertSame($client->id, $props['prefill']['client_id']);
                $this->assertNull($props['prefill']['schedule_id']);
                $this->assertCount(2, $props['prefill']['items']);

                $items = collect($props['prefill']['items'])->keyBy(
                    static fn (array $item): int => (int) $item['expense_ids'][0],
                );

                $this->assertSame('sparepart', $items[$first->id]['type']);
                $this->assertSame('RAM 8GB', $items[$first->id]['description']);
                $this->assertSame('1', $items[$first->id]['qty']);
                $this->assertSame('pcs', $items[$first->id]['unit']);
                $this->assertSame('', $items[$first->id]['unit_price']);
                $this->assertSame([$first->id], $items[$first->id]['expense_ids']);
                $this->assertSame('SSD 512GB', $items[$second->id]['description']);
                $this->assertSame('', $items[$second->id]['unit_price']);

                $this->assertSame(
                    ['type', 'description', 'qty', 'unit', 'unit_price', 'expense_ids'],
                    array_keys($items[$first->id]),
                );

                $encoded = json_encode($props, JSON_THROW_ON_ERROR);
                $this->assertStringNotContainsString('250000', $encoded);
                $this->assertStringNotContainsString('150000', $encoded);
                $this->assertStringNotContainsString('"amount"', $encoded);
            });

        $this->assertNull($first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-22',
                'due_on' => '2026-12-29',
                'work_completed_on' => '2026-12-22',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'sparepart',
                        'description' => 'RAM 8GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'position' => 0,
                        'expense_ids' => [$first->id],
                    ],
                    [
                        'type' => 'sparepart',
                        'description' => 'SSD 512GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '300000',
                        'position' => 1,
                        'expense_ids' => [$second->id],
                    ],
                ],
            ]))
            ->assertRedirect();

        $draft = Document::query()->latest('id')->firstOrFail();
        $this->assertSame('Draft', $draft->status?->value);
        $this->assertSame(700000, $draft->total);

        $items = DB::table('document_items')
            ->where('document_id', $draft->id)
            ->orderBy('position')
            ->get();

        $this->assertCount(2, $items);
        $this->assertSame((int) $items[0]->id, $first->fresh()?->document_item_id);
        $this->assertSame((int) $items[1]->id, $second->fresh()?->document_item_id);

        $audit = DB::table('audit_logs')
            ->where('action', 'expense_linked')
            ->where('entry_type', 'expense')
            ->where('entry_id', $first->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($draft->id, $changes['document_id']);
        $this->assertSame((int) $items[0]->id, $changes['document_item_id']);

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(0, $props['counts']['belum_ditagihkan']);
                $this->assertSame([], $props['expenses']['data']);
            });

        $this->actingAs($admin)
            ->delete("/dokumen/{$draft->id}", ['reason' => 'Batal ditagihkan'])
            ->assertRedirect(route('documents.index', ['tab' => 'invoice']));

        $this->assertNull($first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense_unlinked')->where('entry_type', 'expense')->where('entry_id', $first->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense_unlinked')->where('entry_type', 'expense')->where('entry_id', $second->id)->count());

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(2, $props['counts']['belum_ditagihkan']);
                $this->assertCount(2, $props['expenses']['data']);
            });
    }

    public function test_pengeluaran_klien_berbeda_ditolak_tanpa_perubahan(): void
    {
        $admin = $this->admin();
        [$clientA, $contactA] = $this->clientWithContact('Klinik A');
        [$clientB] = $this->clientWithContact('Klinik B');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $first = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $clientA->id,
            'amount' => 250000,
            'item_name' => 'RAM 8GB',
        ]);
        $second = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $clientB->id,
            'amount' => 150000,
            'item_name' => 'SSD 512GB',
        ]);

        $this->actingAs($admin)
            ->post('/pengeluaran/tagihkan', [
                'type' => 'invoice',
                'expense_ids' => [$first->id, $second->id],
            ])
            ->assertRedirect(route('expenses.index', ['tab' => 'belum_ditagihkan']))
            ->assertSessionHasErrors('expense_ids');

        $this->assertSame(0, Document::query()->count());
        $this->assertNull($first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->get('/dokumen/baru?type=invoice&from_expenses[]='.$first->id.'&from_expenses[]='.$second->id)
            ->assertRedirect(route('expenses.index', ['tab' => 'belum_ditagihkan']))
            ->assertSessionHasErrors('expense_ids');

        $this->assertSame(0, Document::query()->count());

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($clientA, $contactA, [
                'issued_on' => '2026-12-22',
                'due_on' => '2026-12-29',
                'work_completed_on' => '2026-12-22',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'sparepart',
                        'description' => 'RAM 8GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'position' => 0,
                        'expense_ids' => [$first->id],
                    ],
                    [
                        'type' => 'sparepart',
                        'description' => 'SSD 512GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '300000',
                        'position' => 1,
                        'expense_ids' => [$second->id],
                    ],
                ],
            ]))
            ->assertSessionHasErrors('items');

        $this->assertSame(0, Document::query()->count());
        $this->assertNull($first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'expense_linked')->count());
    }

    public function test_pengeluaran_dengan_jadwal_mengisi_klien_dan_jadwal_prefill(): void
    {
        $admin = $this->admin();
        [$client] = $this->clientWithContact('Klinik Jadwal');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => '2026-12-20 09:00:00+07',
        ]);

        $expense = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => null,
            'schedule_id' => $schedule->id,
            'amount' => 125000,
            'item_name' => 'Kipas pendingin',
        ]);

        $target = route('documents.create', [
            'type' => 'quote',
            'from_expenses' => [$expense->id],
        ]);

        $this->actingAs($admin)
            ->post('/pengeluaran/tagihkan', [
                'type' => 'quote',
                'expense_ids' => [$expense->id],
            ])
            ->assertRedirect($target);

        $this->actingAs($admin)
            ->get($target)
            ->assertOk()
            ->assertInertia(function ($page) use ($client, $schedule, $expense): void {
                $props = $page->toArray()['props'];

                $this->assertSame('quote', $props['type']);
                $this->assertSame($client->id, $props['prefill']['client_id']);
                $this->assertSame($schedule->id, $props['prefill']['schedule_id']);
                $this->assertSame([$expense->id], $props['prefill']['items'][0]['expense_ids']);
            });

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan&selected[]='.$expense->id)
            ->assertOk()
            ->assertInertia(function ($page) use ($client, $expense): void {
                $props = $page->toArray()['props'];
                $row = collect($props['expenses']['data'])->firstWhere('id', $expense->id);

                $this->assertNotNull($row);
                $this->assertSame($client->id, $row['client_id']);
                $this->assertSame('Klinik Jadwal', $row['client_name']);
                $this->assertSame('125000', $props['selection']['total']);
            });
    }

    public function test_tautan_ganda_dan_pengeluaran_tertaut_ditolak(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Ganda');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $first = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 250000,
            'item_name' => 'RAM 8GB',
        ]);
        $second = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 150000,
            'item_name' => 'SSD 512GB',
        ]);

        $item = static fn (int $expenseId, string $description): array => [
            'type' => 'sparepart',
            'description' => $description,
            'qty' => '1',
            'unit' => 'pcs',
            'unit_price' => '400000',
            'expense_ids' => [$expenseId],
        ];

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-22',
                'due_on' => '2026-12-29',
                'work_completed_on' => '2026-12-22',
                'discount' => '0',
                'items' => [$item($first->id, 'RAM 8GB')],
            ]))
            ->assertRedirect();

        $draft = Document::query()->firstOrFail();
        $linkedItemId = (int) DB::table('document_items')->where('document_id', $draft->id)->value('id');
        $this->assertSame($linkedItemId, $first->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-23',
                'due_on' => '2026-12-30',
                'work_completed_on' => '2026-12-23',
                'discount' => '0',
                'items' => [$item($first->id, 'RAM 8GB')],
            ]))
            ->assertSessionHasErrors('items');

        $this->assertSame(1, Document::query()->count());
        $this->assertSame($linkedItemId, $first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-23',
                'due_on' => '2026-12-30',
                'work_completed_on' => '2026-12-23',
                'discount' => '0',
                'items' => [
                    $item($second->id, 'SSD 512GB'),
                    [
                        'type' => 'sparepart',
                        'description' => 'SSD duplikat',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'expense_ids' => [$second->id],
                    ],
                ],
            ]))
            ->assertSessionHasErrors('items');

        $this->assertSame(1, Document::query()->count());
        $this->assertNull($second->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan&selected[]='.$first->id.'&selected[]='.$second->id)
            ->assertOk()
            ->assertInertia(function ($page) use ($second): void {
                $props = $page->toArray()['props'];
                $this->assertSame([$second->id], $props['selection']['ids']);
                $this->assertSame('150000', $props['selection']['total']);
                $this->assertSame(1, $props['selection']['count']);
            });

        $this->actingAs($admin)
            ->post('/pengeluaran/tagihkan', [
                'type' => 'invoice',
                'expense_ids' => [$first->id],
            ])
            ->assertRedirect(route('expenses.index', ['tab' => 'belum_ditagihkan']))
            ->assertSessionHasErrors('expense_ids');
    }

    public function test_menghapus_item_draft_dan_item_dokumen_terbuka_melepas_tautan(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Lepas');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $first = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 250000,
            'item_name' => 'RAM 8GB',
        ]);
        $second = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 150000,
            'item_name' => 'SSD 512GB',
        ]);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-22',
                'due_on' => '2026-12-29',
                'work_completed_on' => '2026-12-22',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'sparepart',
                        'description' => 'RAM 8GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'position' => 0,
                        'expense_ids' => [$first->id],
                    ],
                    [
                        'type' => 'sparepart',
                        'description' => 'SSD 512GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '300000',
                        'position' => 1,
                        'expense_ids' => [$second->id],
                    ],
                    [
                        'type' => 'jasa',
                        'description' => 'Instalasi',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '100000',
                        'position' => 2,
                    ],
                ],
            ]))
            ->assertRedirect();

        $draft = Document::query()->firstOrFail();
        $items = DB::table('document_items')
            ->where('document_id', $draft->id)
            ->orderBy('position')
            ->get();
        $itemFirst = $items[0];
        $itemSecond = $items[1];
        $itemService = $items[2];

        $this->assertSame((int) $itemFirst->id, $first->fresh()?->document_item_id);
        $this->assertSame((int) $itemSecond->id, $second->fresh()?->document_item_id);

        $this->actingAs($admin)
            ->put("/dokumen/{$draft->id}", $this->invoicePayload($client, $contact, [
                'version' => 1,
                'issued_on' => '2026-12-22',
                'due_on' => '2026-12-29',
                'work_completed_on' => '2026-12-22',
                'discount' => '0',
                'items' => [
                    [
                        'id' => (int) $itemFirst->id,
                        'type' => 'sparepart',
                        'description' => 'RAM 8GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'position' => 0,
                        'expense_ids' => [$first->id],
                    ],
                    [
                        'id' => (int) $itemService->id,
                        'type' => 'jasa',
                        'description' => 'Instalasi',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '100000',
                        'position' => 1,
                    ],
                ],
            ]))
            ->assertRedirect(route('documents.index', ['tab' => 'invoice']));

        $this->assertSame((int) $itemFirst->id, $first->fresh()?->document_item_id);
        $this->assertNull($second->fresh()?->document_item_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense_unlinked')->where('entry_type', 'expense')->where('entry_id', $second->id)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'expense_unlinked')->where('entry_id', $first->id)->count());

        $this->finalizeInvoice($draft, $admin);
        $this->assertSame('Terkirim', $draft->fresh()?->status?->value);

        $this->actingAs($admin)
            ->post("/dokumen/{$draft->id}/buka-kunci", ['reason' => 'Koreksi item setelah pengecekan lapangan'])
            ->assertRedirect("/dokumen/{$draft->id}");

        $unlocked = $draft->fresh();
        $this->assertNotNull($unlocked?->unlocked_at);
        $this->assertSame(4, $unlocked?->version);

        $this->actingAs($admin)
            ->put("/dokumen/{$draft->id}", $this->invoicePayload($client, $contact, [
                'version' => 4,
                'issued_on' => '2026-12-22',
                'due_on' => '2026-12-29',
                'work_completed_on' => '2026-12-22',
                'discount' => '0',
                'items' => [
                    [
                        'id' => (int) $itemService->id,
                        'type' => 'jasa',
                        'description' => 'Instalasi',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '100000',
                        'position' => 0,
                    ],
                ],
            ]))
            ->assertRedirect(route('documents.edit', $draft));

        $this->assertNull($first->fresh()?->document_item_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense_unlinked')->where('entry_type', 'expense')->where('entry_id', $first->id)->count());

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan')
            ->assertOk()
            ->assertInertia(function ($page) use ($first, $second): void {
                $props = $page->toArray()['props'];
                $ids = array_map(static fn (array $row): int => (int) $row['id'], $props['expenses']['data']);
                $this->assertEqualsCanonicalizing([$first->id, $second->id], $ids);
            });
    }
}
