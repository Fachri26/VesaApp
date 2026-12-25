<?php

namespace Tests\Feature\Web;

use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dapat_mencatat_pengeluaran_dengan_props_eksplisit_dan_audit(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klinik Sehat']);
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $this->actingAs($admin)
            ->post('/pengeluaran', [
                'amount' => '250000',
                'category_id' => $sparepart->id,
                'spent_on' => '2026-12-22',
                'item_name' => 'RAM 8GB',
                'supplier' => 'Toko Sinar Jaya',
                'notes' => 'Untuk upgrade komputer',
                'status' => 'sudah_dibayar',
                'paid_on' => '2026-12-22',
                'client_id' => $client->id,
                'schedule_id' => null,
            ])
            ->assertRedirect(route('expenses.index'));

        $expense = Expense::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^P-\d+$/', $expense->code);
        $this->assertSame(250000, $expense->amount);
        $this->assertSame('2026-12-22', $expense->spent_on?->toDateString());
        $this->assertSame('2026-12-22', $expense->paid_on?->toDateString());
        $this->assertSame(ExpenseStatus::SudahDibayar, $expense->status);
        $this->assertSame(1, $expense->version);
        $this->assertSame($client->id, $expense->client_id);
        $this->assertSame('RAM 8GB', $expense->item_name);

        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'expense',
            'entry_id' => $expense->id,
            'version' => 1,
            'source' => 'admin',
        ]);

        $audit = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->where('action', 'expense.created')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);

        $this->actingAs($admin)
            ->get('/pengeluaran')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Expenses/Index');
                $props = $page->toArray()['props'];

                $this->assertSame(
                    ['tab', 'search', 'from', 'to', 'category_id', 'client_id', 'status'],
                    array_keys($props['filters']),
                );
                $this->assertSame('250000', $props['total']);
                $this->assertCount(1, $props['expenses']['data']);
                $row = $props['expenses']['data'][0];
                $this->assertSame(250000, $row['amount']);
                $this->assertSame('Belum ditagihkan', $row['status_label']);
                $this->assertFalse($row['locked']);
                $this->assertSame(
                    [
                        'id', 'code', 'category_id', 'category_name', 'client_id', 'client_name',
                        'schedule_id', 'schedule_code', 'amount', 'spent_on', 'paid_on', 'item_name',
                        'supplier', 'notes', 'status', 'status_key', 'status_label', 'version',
                        'document_item_id', 'document_status', 'locked',
                    ],
                    array_keys($row),
                );
            });

        $this->actingAs($admin)
            ->get('/pengeluaran/baru')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Expenses/Form');
                $props = $page->toArray()['props'];
                $this->assertNull($props['expense']);
                $this->assertArrayHasKey('categories', $props);
                $this->assertArrayHasKey('clients', $props);
                $this->assertArrayHasKey('schedules', $props);
                $this->assertSame(['spent_on', 'paid_on'], array_keys($props['defaults']));
            });

        $this->actingAs($admin)
            ->get("/pengeluaran/{$expense->id}/ubah")
            ->assertOk()
            ->assertInertia(function ($page) use ($expense) {
                $page->component('Expenses/Form');
                $props = $page->toArray()['props'];
                $this->assertSame($expense->id, $props['expense']['id']);
                $this->assertSame(250000, $props['expense']['amount']);
                $this->assertFalse($props['expense']['locked']);
                $this->assertSame(1, $props['expense']['version']);
            });
    }

    public function test_total_filter_tab_utang_dan_penandaan_sudah_dibayar(): void
    {
        $admin = $this->admin();
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);
        $transport = ExpenseCategory::factory()->create(['name' => 'transport']);
        $client = Client::factory()->create();

        $billable = Expense::factory()->create([
            'category_id' => $sparepart->id,
            'client_id' => $client->id,
            'amount' => 250000,
            'spent_on' => '2026-12-22',
            'paid_on' => '2026-12-22',
            'supplier' => 'Toko Sinar Jaya',
        ]);
        Expense::factory()->create([
            'category_id' => $transport->id,
            'client_id' => null,
            'amount' => 150000,
            'spent_on' => '2026-12-21',
            'paid_on' => '2026-12-21',
        ]);
        $debt = Expense::factory()->belumDibayar()->create([
            'category_id' => $transport->id,
            'client_id' => null,
            'amount' => 99999,
            'spent_on' => '2026-12-20',
            'supplier' => 'Bengkel Contoh',
        ]);
        $deleted = Expense::factory()->create([
            'category_id' => $transport->id,
            'amount' => 77777,
            'spent_on' => '2026-12-19',
        ]);
        $deleted->delete();

        $this->actingAs($admin)
            ->get('/pengeluaran?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame('499999', $props['total']);
                $this->assertCount(3, $props['expenses']['data']);
                $this->assertSame(
                    ['semua' => 3, 'belum_ditagihkan' => 1, 'utang' => 1],
                    $props['counts'],
                );
            });

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=utang')
            ->assertOk()
            ->assertInertia(function ($page) use ($debt) {
                $props = $page->toArray()['props'];
                $this->assertSame('99999', $props['total']);
                $this->assertCount(1, $props['expenses']['data']);
                $this->assertSame($debt->id, $props['expenses']['data'][0]['id']);
                $this->assertSame('Utang pemasok', $props['expenses']['data'][0]['status_label']);
            });

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=belum_ditagihkan')
            ->assertOk()
            ->assertInertia(function ($page) use ($billable) {
                $props = $page->toArray()['props'];
                $this->assertSame('250000', $props['total']);
                $this->assertCount(1, $props['expenses']['data']);
                $this->assertSame($billable->id, $props['expenses']['data'][0]['id']);
            });

        $this->actingAs($admin)
            ->get('/pengeluaran?search=Sinar')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame('250000', $props['total']);
                $this->assertCount(1, $props['expenses']['data']);
            });

        $this->actingAs($admin)
            ->put("/pengeluaran/{$debt->id}", $this->payload($debt->fresh(), [
                'status' => 'sudah_dibayar',
                'paid_on' => '2026-12-24',
            ]))
            ->assertRedirect(route('expenses.edit', $debt));

        $debt->refresh();
        $this->assertSame(ExpenseStatus::SudahDibayar, $debt->status);
        $this->assertSame('2026-12-24', $debt->paid_on?->toDateString());
        $this->assertSame(2, $debt->version);

        $audit = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $debt->id)
            ->where('action', 'expense.updated')
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode($audit->changes, true);
        $this->assertArrayHasKey('paid_on', $changes);
        $this->assertSame('belum_dibayar', $changes['status']['from']);
        $this->assertSame('sudah_dibayar', $changes['status']['to']);

        $this->actingAs($admin)
            ->get('/pengeluaran?tab=utang')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('expenses.total', 0));
    }

    public function test_pengeluaran_tertaut_dokumen_final_tidak_dapat_dihapus_tanpa_alasan_atau_diubah_nominalnya(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->create();
        $category = ExpenseCategory::factory()->create(['name' => 'sparepart']);
        $invoice = Document::factory()->create(['client_id' => $client->id]);
        $item = DocumentItem::factory()->create(['document_id' => $invoice->id]);
        DB::transaction(function () use ($invoice): void {
            $number = DB::selectOne('SELECT public.fn_document_allocate_number(?, ?) AS number', [$invoice->id, 'uji'])->number;
            DB::select(
                'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)',
                [$invoice->id, $number, '{}', null, 'uji'],
            );
        });
        $expense = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'document_item_id' => $item->id,
            'amount' => 200000,
            'version' => 1,
        ]);

        $this->actingAs($admin)
            ->get("/pengeluaran/{$expense->id}/ubah")
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertTrue($props['expense']['locked']);
                $this->assertSame('Terkirim', $props['expense']['document_status']);
            });

        $this->actingAs($admin)
            ->delete("/pengeluaran/{$expense->id}")
            ->assertSessionHasErrors('reason');

        $this->assertNull($expense->fresh()->deleted_at);

        $this->actingAs($admin)
            ->put("/pengeluaran/{$expense->id}", $this->payload($expense->fresh(), ['amount' => 250000]))
            ->assertSessionHasErrors('amount');

        $expense->refresh();
        $this->assertSame(200000, $expense->amount);
        $this->assertSame(1, $expense->version);

        $this->actingAs($admin)
            ->put("/pengeluaran/{$expense->id}", $this->payload($expense->fresh(), ['supplier' => 'Pemasok Baru']))
            ->assertRedirect(route('expenses.edit', $expense));

        $expense->refresh();
        $this->assertSame('Pemasok Baru', $expense->supplier);
        $this->assertSame(2, $expense->version);

        $this->actingAs($admin)
            ->put("/pengeluaran/{$expense->id}", $this->payload($expense->fresh(), [
                'version' => 1,
                'supplier' => 'Pemasok Lama',
            ]))
            ->assertStatus(409);

        $expense->refresh();
        $this->assertSame('Pemasok Baru', $expense->supplier);
        $this->assertSame(2, $expense->version);

        $this->actingAs($admin)
            ->delete("/pengeluaran/{$expense->id}", ['reason' => 'Salah catat'])
            ->assertRedirect(route('expenses.index'));

        $cancelled = Expense::withTrashed()->findOrFail($expense->id);
        $this->assertNotNull($cancelled->deleted_at);
        $this->assertSame($item->id, $cancelled->document_item_id);

        $audit = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->where('action', 'expense.cancelled')
            ->first();
        $this->assertNotNull($audit);
        $changes = json_decode($audit->changes, true);
        $this->assertSame('Salah catat', $changes['reason']);

        $draft = Document::factory()->create(['client_id' => $client->id, 'status' => 'Draft', 'number' => null]);
        $draftItem = DocumentItem::factory()->create(['document_id' => $draft->id]);
        $draftExpense = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'document_item_id' => $draftItem->id,
        ]);

        $this->actingAs($admin)
            ->delete("/pengeluaran/{$draftExpense->id}")
            ->assertRedirect(route('expenses.index'));

        $this->assertNotNull($draftExpense->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_logs', [
            'entry_type' => 'expense',
            'entry_id' => $draftExpense->id,
            'action' => 'expense.deleted',
        ]);
    }

    public function test_kategori_unik_case_insensitive_dapat_diganti_dinonaktifkan_dan_tidak_ditawarkan(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/pengeluaran/kategori', ['name' => '  Jasa Servis  '])
            ->assertRedirect(route('expenses.categories.index'));

        $category = ExpenseCategory::query()->firstOrFail();
        $this->assertSame('Jasa Servis', $category->name);
        $this->assertTrue($category->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'entry_type' => 'expense_category',
            'entry_id' => $category->id,
            'action' => 'create',
        ]);

        $this->actingAs($admin)
            ->post('/pengeluaran/kategori', ['name' => 'jasa servis'])
            ->assertSessionHasErrors('name');
        $this->assertSame(1, ExpenseCategory::query()->count());

        $this->actingAs($admin)
            ->put("/pengeluaran/kategori/{$category->id}", ['name' => 'Jasa Elektronik', 'is_active' => true])
            ->assertRedirect(route('expenses.categories.index'));

        $category->refresh();
        $this->assertSame('Jasa Elektronik', $category->name);
        $this->assertDatabaseHas('audit_logs', [
            'entry_type' => 'expense_category',
            'entry_id' => $category->id,
            'action' => 'update',
        ]);

        Expense::factory()->create(['category_id' => $category->id]);

        $this->actingAs($admin)
            ->get('/pengeluaran/kategori')
            ->assertOk()
            ->assertInertia(function ($page) use ($category) {
                $page->component('Expenses/Categories');
                $props = $page->toArray()['props'];
                $row = collect($props['categories'])->firstWhere('id', $category->id);
                $this->assertNotNull($row);
                $this->assertSame(1, $row['usage_count']);
                $this->assertTrue($row['is_active']);
            });

        $this->actingAs($admin)
            ->put("/pengeluaran/kategori/{$category->id}", ['name' => 'Jasa Elektronik', 'is_active' => false])
            ->assertRedirect(route('expenses.categories.index'));

        $this->assertFalse($category->fresh()->is_active);

        $this->actingAs($admin)
            ->get('/pengeluaran/baru')
            ->assertOk()
            ->assertInertia(function ($page) use ($category) {
                $props = $page->toArray()['props'];
                $ids = array_column($props['categories'], 'id');
                $this->assertNotContains($category->id, $ids);
            });

        $this->actingAs($admin)
            ->post('/pengeluaran', [
                'amount' => 100000,
                'category_id' => $category->id,
                'spent_on' => '2026-12-25',
                'item_name' => 'Jasa',
                'status' => 'sudah_dibayar',
            ])
            ->assertSessionHasErrors('category_id');

        $this->assertSame(1, Expense::query()->count());
    }

    public function test_validasi_sparepart_jadwal_klien_status_utang_dan_akses_non_admin(): void
    {
        $admin = $this->admin();
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);
        $transport = ExpenseCategory::factory()->create(['name' => 'transport']);
        $clientA = Client::factory()->create();
        $clientB = Client::factory()->create();
        $schedule = Schedule::factory()->create(['client_id' => $clientA->id]);

        $this->actingAs($admin)
            ->post('/pengeluaran', [
                'amount' => 150000,
                'category_id' => $sparepart->id,
                'spent_on' => '2026-12-25',
                'item_name' => '',
                'status' => 'sudah_dibayar',
            ])
            ->assertSessionHasErrors('item_name');

        $this->actingAs($admin)
            ->post('/pengeluaran', [
                'amount' => 150000,
                'category_id' => $transport->id,
                'spent_on' => '2026-12-25',
                'status' => 'sudah_dibayar',
                'client_id' => $clientB->id,
                'schedule_id' => $schedule->id,
            ])
            ->assertSessionHasErrors('schedule_id');

        $this->actingAs($admin)
            ->post('/pengeluaran', [
                'amount' => 150000,
                'category_id' => $transport->id,
                'spent_on' => '2026-12-25',
                'status' => 'sudah_dibayar',
                'schedule_id' => $schedule->id,
            ])
            ->assertSessionHasErrors('schedule_id');

        $this->assertSame(0, Expense::query()->count());

        $this->actingAs($admin)
            ->post('/pengeluaran', [
                'amount' => 150000,
                'category_id' => $transport->id,
                'spent_on' => '2026-12-25',
                'item_name' => 'Bensin',
                'status' => 'belum_dibayar',
                'paid_on' => '2026-12-25',
            ])
            ->assertRedirect(route('expenses.index'));

        $expense = Expense::query()->firstOrFail();
        $this->assertSame(ExpenseStatus::BelumDibayar, $expense->status);
        $this->assertNull($expense->paid_on);
        $this->assertSame(1, $expense->version);

        $developer = User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);

        $this->actingAs($developer)->get('/pengeluaran')->assertForbidden();
        $this->actingAs($developer)->post('/pengeluaran/kategori', ['name' => 'Lain'])->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Expense $expense, array $overrides = []): array
    {
        return array_merge([
            'version' => $expense->version,
            'amount' => (string) $expense->amount,
            'category_id' => $expense->category_id,
            'spent_on' => $expense->spent_on?->toDateString(),
            'item_name' => $expense->item_name,
            'supplier' => $expense->supplier,
            'notes' => $expense->notes,
            'status' => $expense->status?->value ?? (string) $expense->status,
            'paid_on' => $expense->paid_on?->toDateString(),
            'client_id' => $expense->client_id,
            'schedule_id' => $expense->schedule_id,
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
}
