<?php

namespace Tests\Feature\Database;

use App\Enums\ExpenseCategorySeed;
use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExpenseSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_membuat_tujuh_kategori_awal_dan_idempoten(): void
    {
        $this->seed(ExpenseCategorySeeder::class);
        $this->seed(ExpenseCategorySeeder::class);

        $names = ExpenseCategory::query()->orderBy('id')->pluck('name')->all();

        $this->assertSame(
            ['sparepart', 'material instalasi', 'transport', 'alat', 'konsumsi', 'komunikasi', 'lain-lain'],
            $names,
        );
        $this->assertSame(ExpenseCategorySeed::names(), $names);
        $this->assertDatabaseCount('expense_categories', 7);
    }

    public function test_nama_kategori_unik_case_insensitive_dan_di_trim(): void
    {
        ExpenseCategory::query()->create(['name' => 'sparepart']);

        $this->assertQueryFails(fn () => ExpenseCategory::query()->create(['name' => 'Sparepart']));
        $this->assertQueryFails(fn () => ExpenseCategory::query()->create(['name' => ' sparepart ']));
        $this->assertQueryFails(fn () => ExpenseCategory::query()->create(['name' => '   ']));

        $this->assertDatabaseCount('expense_categories', 1);
    }

    public function test_kode_pengeluaran_memakai_sequence_p_dan_unik(): void
    {
        $first = Expense::factory()->create();
        $second = Expense::factory()->create();
        $explicit = Expense::factory()->create(['code' => 'P-999']);

        $this->assertMatchesRegularExpression('/^P-\d+$/', $first->code);
        $this->assertMatchesRegularExpression('/^P-\d+$/', $second->code);
        $this->assertNotSame($first->code, $second->code);
        $this->assertSame((int) substr($first->code, 2) + 1, (int) substr($second->code, 2));
        $this->assertSame('P-999', $explicit->code);

        $this->assertQueryFails(fn () => Expense::factory()->create(['code' => 'P-999']));
    }

    public function test_kode_tidak_memakai_penghitung_dokumen(): void
    {
        Expense::factory()->create();

        $this->assertSame(0, DB::table('document_counters')->count());
        $this->assertTrue(DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_class WHERE relname = 'expense_code_seq') AS exists")->exists);
    }

    public function test_amount_hanya_menerima_rupiah_bulat_positif(): void
    {
        $category = ExpenseCategory::factory()->create();

        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '100.5'));
        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '0'));
        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '-5000'));

        $this->rawInsertExpense($category->id, '1500000');
        $this->assertSame('1500000', DB::table('expenses')->where('code', 'like', 'P-raw-%')->value('amount'));

        $model = Expense::factory()->create(['amount' => 375000]);
        $this->assertSame(375000, $model->fresh()->amount);
        $this->assertIsInt($model->fresh()->amount);
    }

    public function test_status_dan_paid_on_konsisten(): void
    {
        $category = ExpenseCategory::factory()->create();

        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '1000', 'belum_dibayar', '2026-12-24'));
        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '1000', 'sudah_dibayar', null));
        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '1000', 'utang', '2026-12-24'));

        $this->rawInsertExpense($category->id, '1000', 'belum_dibayar', null);
        $this->rawInsertExpense($category->id, '2000', 'sudah_dibayar', '2026-12-24');

        $this->assertSame(2, Expense::query()->count());
    }

    public function test_status_menunggu_konfirmasi_wajib_paid_on_null(): void
    {
        $category = ExpenseCategory::factory()->create();

        $this->assertQueryFails(fn () => $this->rawInsertExpense($category->id, '1000', 'menunggu_konfirmasi', '2026-12-24'));

        $this->rawInsertExpense($category->id, '1000', 'menunggu_konfirmasi', null);

        $model = Expense::factory()->create([
            'spent_on' => '2026-12-24',
            'paid_on' => '2026-12-24',
            'status' => ExpenseStatus::MenungguKonfirmasi,
        ]);

        $this->assertSame(ExpenseStatus::MenungguKonfirmasi, $model->fresh()->status);
        $this->assertNull($model->fresh()->paid_on);
    }

    public function test_parse_result_id_unik_parsial_dan_null_boleh_berulang(): void
    {
        $category = ExpenseCategory::factory()->create();
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $first = DB::table('pesan_masuk')->insertGetId([
            'update_id' => 981001,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'raw_text' => 'beli ram',
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC'),
            'received_at' => now('UTC'),
        ]);
        $second = DB::table('pesan_masuk')->insertGetId([
            'update_id' => 981002,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'raw_text' => 'beli ram lagi',
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC'),
            'received_at' => now('UTC'),
        ]);
        $parseResult = (int) DB::table('parse_results')->insertGetId([
            'message_id' => $first,
            'result' => json_encode(['entries' => []]),
            'confidence' => 0.9,
            'created_at' => now('UTC'),
        ]);

        $this->assertTrue(Schema::hasColumn('expenses', 'parse_result_id'));

        $one = Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
            'parse_result_id' => $parseResult,
        ]);
        $this->assertSame($parseResult, $one->fresh()->parse_result_id);

        $this->assertQueryFails(fn () => Expense::factory()->create([
            'category_id' => $category->id,
            'parse_result_id' => $parseResult,
        ]));

        $two = Expense::factory()->create(['category_id' => $category->id, 'parse_result_id' => null]);
        $three = Expense::factory()->create(['category_id' => $category->id, 'parse_result_id' => null]);

        $this->assertNull($two->fresh()->parse_result_id);
        $this->assertNull($three->fresh()->parse_result_id);

        DB::table('parse_results')->where('id', $parseResult)->delete();
        $this->assertNull($one->fresh()->parse_result_id);
    }

    public function test_default_aplikasi_sudah_dibayar_dengan_paid_on_sama_dengan_spent_on(): void
    {
        $paid = Expense::factory()->create([
            'spent_on' => '2026-12-24',
            'paid_on' => null,
            'status' => null,
        ]);

        $this->assertSame(ExpenseStatus::SudahDibayar, $paid->fresh()->status);
        $this->assertSame('2026-12-24', $paid->fresh()->paid_on->toDateString());

        $unpaid = Expense::factory()->create([
            'spent_on' => '2026-12-24',
            'paid_on' => '2026-12-24',
            'status' => ExpenseStatus::BelumDibayar,
        ]);

        $this->assertSame(ExpenseStatus::BelumDibayar, $unpaid->fresh()->status);
        $this->assertNull($unpaid->fresh()->paid_on);

        $explicit = Expense::factory()->create([
            'spent_on' => '2026-12-20',
            'paid_on' => '2026-12-24',
        ]);
        $this->assertSame('2026-12-24', $explicit->fresh()->paid_on->toDateString());

        $factoryUnpaid = Expense::factory()->belumDibayar()->create();
        $this->assertSame(ExpenseStatus::BelumDibayar, $factoryUnpaid->fresh()->status);
        $this->assertNull($factoryUnpaid->fresh()->paid_on);
    }

    public function test_kategori_yang_dipakai_tidak_dapat_dihapus(): void
    {
        $expense = Expense::factory()->create();

        $this->assertQueryFails(fn () => $expense->category->delete());
        $this->assertDatabaseHas('expense_categories', ['id' => $expense->category_id]);
    }

    public function test_client_dan_schedule_opsional_di_null_kan_saat_dihapus_dan_document_item_id_tersedia(): void
    {
        $client = Client::factory()->create();
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);
        $expense = Expense::factory()->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
            'document_item_id' => null,
        ]);

        $this->assertTrue(Schema::hasColumn('expenses', 'document_item_id'));
        $this->assertTrue(Schema::hasColumn('expenses', 'item_name'));
        $this->assertTrue(Schema::hasColumn('expenses', 'supplier'));
        $this->assertTrue(Schema::hasColumn('expenses', 'notes'));

        $schedule->forceDelete();
        $client->delete();

        $fresh = $expense->fresh();
        $this->assertNull($fresh->schedule_id);
        $this->assertNull($fresh->client_id);
    }

    public function test_soft_delete_version_dan_indeks_tersedia(): void
    {
        $expense = Expense::factory()->create();
        $expense->delete();

        $this->assertSoftDeleted('expenses', ['id' => $expense->id]);
        $this->assertNotNull(DB::table('expenses')->where('id', $expense->id)->value('deleted_at'));

        $this->assertQueryFails(fn () => DB::table('expenses')->where('id', $expense->id)->update(['version' => 0]));

        $indexes = collect(DB::select("SELECT indexname FROM pg_indexes WHERE tablename = 'expenses'"))
            ->pluck('indexname')
            ->all();

        foreach ([
            'expenses_spent_on_index',
            'expenses_paid_on_index',
            'expenses_category_id_index',
            'expenses_client_id_index',
            'expenses_schedule_id_index',
            'expenses_document_item_id_index',
            'expenses_amount_spent_on_index',
        ] as $index) {
            $this->assertContains($index, $indexes);
        }
    }

    public function test_enum_dan_model_relations(): void
    {
        $this->assertSame(
            ['sudah_dibayar', 'belum_dibayar', 'menunggu_konfirmasi'],
            array_map(fn (ExpenseStatus $s) => $s->value, ExpenseStatus::cases()),
        );

        $expense = Expense::factory()->create();

        $this->assertInstanceOf(ExpenseCategory::class, $expense->category);
        $this->assertSame('expense', $expense->entryType());
        $this->assertSame(1, $expense->versionNumber());
        $this->assertSame(1, $expense->category->expenses()->count());
    }

    private function rawInsertExpense(
        int $categoryId,
        string $amountLiteral,
        string $status = 'sudah_dibayar',
        ?string $paidOn = '2026-12-24',
    ): void {
        $paid = $paidOn === null ? 'NULL' : "'".$paidOn."'";
        $code = 'P-raw-'.bin2hex(random_bytes(4));

        DB::statement(
            "INSERT INTO expenses (code, category_id, amount, spent_on, paid_on, status) VALUES (?, ?, {$amountLiteral}, '2026-12-24', {$paid}, ?)",
            [$code, $categoryId, $status],
        );
    }

    private function assertQueryFails(callable $callback): void
    {
        try {
            // Savepoint agar transaksi RefreshDatabase tetap sehat setelah query ditolak.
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
