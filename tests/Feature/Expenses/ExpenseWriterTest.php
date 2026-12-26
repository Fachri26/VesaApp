<?php

namespace Tests\Feature\Expenses;

use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Services\Bot\ExpenseReplyFormatter;
use App\Services\Expenses\ExpenseDraft;
use App\Services\Expenses\ExpenseWriter;
use Carbon\CarbonImmutable;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class ExpenseWriterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ExpenseCategorySeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_clear_expense_saves_code_version_history_audit_and_reply_buttons(): void
    {
        $client = $this->client('Bu Contoh');
        $parseResultId = $this->parseResult();

        $expense = app(ExpenseWriter::class)->createFromBot(
            $this->draft([
                'client_id' => $client->id,
                'amount' => 250_000,
                'category' => 'sparepart',
                'item_name' => 'ram',
                'supplier' => 'Toko Komputer Jaya',
                'catatan' => 'RAM 8GB',
                'payment_status' => 'sudah',
                'tanggal_wib' => '2026-12-23',
            ]),
            'sudah_dibayar',
            'bot',
            $parseResultId,
            '1001',
        );

        $this->assertMatchesRegularExpression('/^P-\d+$/', $expense->code);
        $this->assertSame(1, $expense->version);
        $this->assertSame(250_000, $expense->amount);
        $this->assertIsInt($expense->amount);
        $this->assertSame(ExpenseStatus::SudahDibayar, $expense->status);
        $this->assertSame('2026-12-23', $expense->spent_on->toDateString());
        $this->assertSame('2026-12-23', $expense->paid_on?->toDateString());
        $this->assertSame('ram', $expense->item_name);
        $this->assertSame('Toko Komputer Jaya', $expense->supplier);
        $this->assertSame('RAM 8GB', $expense->notes);
        $this->assertSame($client->id, $expense->client_id);
        $this->assertNull($expense->schedule_id);
        $this->assertSame($parseResultId, $expense->parse_result_id);
        $this->assertSame('sparepart', $expense->category?->name);

        $versions = DB::table('entry_versions')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->get();
        $this->assertCount(1, $versions);
        $this->assertSame('bot', $versions->first()->source);
        $this->assertSame($parseResultId, (int) $versions->first()->parse_result_id);
        $this->assertSame(1, (int) $versions->first()->version);

        $audits = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->get();
        $this->assertCount(1, $audits);
        $this->assertSame('1001', $audits->first()->actor);
        $this->assertSame('expense.created', $audits->first()->action);

        $reply = app(ExpenseReplyFormatter::class)->format($expense->fresh());
        $this->assertStringContainsString($expense->code, $reply['text']);
        $this->assertStringContainsString('Rp 250.000', $reply['text']);
        $this->assertStringContainsString('Rabu, 23 Desember 2026', $reply['text']);
        $this->assertStringContainsString('ram', $reply['text']);
        $this->assertStringContainsString('kategori sparepart', $reply['text']);
        $this->assertStringContainsString('Bu Contoh', $reply['text']);
        $this->assertStringContainsString('status sudah dibayar', $reply['text']);
        $this->assertCount(1, $reply['buttons']);
        $this->assertCount(3, $reply['buttons'][0]);

        $callbacks = array_column($reply['buttons'][0], 'callback_data');
        $this->assertSame([
            "p:{$expense->id}:batal:1",
            "p:{$expense->id}:ubah:1",
            "p:{$expense->id}:replay:1",
        ], $callbacks);

        foreach ($callbacks as $callback) {
            $this->assertLessThanOrEqual(64, strlen($callback));
        }
    }

    public function test_category_alias_fallback_and_sparepart_item_requirement(): void
    {
        $writer = app(ExpenseWriter::class);

        $material = $writer->createFromBot(
            $this->draft([
                'amount' => 120_000,
                'category' => 'material',
                'tanggal_wib' => '2026-12-23',
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );
        $this->assertSame('material instalasi', $material->category?->name);

        $unknown = $writer->createFromBot(
            $this->draft([
                'amount' => 40_000,
                'category' => 'elektronik',
                'tanggal_wib' => '2026-12-23',
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );
        $this->assertSame('lain-lain', $unknown->category?->name);

        ExpenseCategory::query()->where('name', 'alat')->update(['is_active' => false]);

        $inactive = $writer->createFromBot(
            $this->draft([
                'amount' => 50_000,
                'category' => 'alat',
                'tanggal_wib' => '2026-12-23',
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );
        $this->assertSame('lain-lain', $inactive->category?->name);

        $this->expectException(InvalidArgumentException::class);
        $writer->createFromBot(
            $this->draft([
                'amount' => 90_000,
                'category' => 'sparepart',
                'item_name' => null,
                'tanggal_wib' => '2026-12-23',
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );
    }

    public function test_invalid_amount_and_status_are_rejected(): void
    {
        $writer = app(ExpenseWriter::class);

        foreach ([0, -1, 250_000.0, '250000', null] as $index => $amount) {
            try {
                $writer->createFromBot(
                    $this->draft([
                        'amount' => $amount,
                        'category' => 'lain-lain',
                        'tanggal_wib' => '2026-12-23',
                    ]),
                    'sudah_dibayar',
                    'bot',
                    $this->parseResult(),
                    '1001',
                );
                $this->fail("Nominal tidak valid #{$index} seharusnya ditolak.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $writer->createFromBot(
            $this->draft([
                'amount' => 10_000,
                'category' => 'lain-lain',
                'tanggal_wib' => '2026-12-23',
            ]),
            'utang',
            'bot',
            $this->parseResult(),
            '1001',
        );
    }

    public function test_payment_status_and_waiting_confirmation_set_paid_on_correctly(): void
    {
        $writer = app(ExpenseWriter::class);

        $unpaid = $writer->createFromBot(
            $this->draft([
                'amount' => 150_000,
                'category' => 'sparepart',
                'item_name' => 'kabel',
                'payment_status' => 'belum',
                'tanggal_wib' => '2026-12-23',
            ]),
            'belum_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );

        $this->assertSame(ExpenseStatus::BelumDibayar, $unpaid->status);
        $this->assertSame('2026-12-23', $unpaid->spent_on->toDateString());
        $this->assertNull($unpaid->paid_on);

        $waiting = $writer->createFromBot(
            $this->draft([
                'amount' => 1_500_000,
                'category' => 'lain-lain',
                'tanggal_wib' => '2026-12-23',
            ]),
            'menunggu_konfirmasi',
            'system',
            $this->parseResult(),
            'system',
        );

        $this->assertSame(ExpenseStatus::MenungguKonfirmasi, $waiting->status);
        $this->assertNull($waiting->paid_on);
        $this->assertSame('system', DB::table('entry_versions')
            ->where('entry_type', 'expense')
            ->where('entry_id', $waiting->id)
            ->value('source'));
        $this->assertSame('system', DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $waiting->id)
            ->value('actor'));
    }

    public function test_spent_on_uses_tanggal_wib_or_message_day_and_client_schedule_are_optional(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 18:00:00', 'UTC'));

        $writer = app(ExpenseWriter::class);

        $today = $writer->createFromBot(
            $this->draft([
                'amount' => 30_000,
                'category' => 'transport',
                'client_id' => null,
                'tanggal_wib' => null,
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );

        $this->assertSame('2026-12-25', $today->spent_on->toDateString());
        $this->assertSame('2026-12-25', $today->paid_on?->toDateString());
        $this->assertNull($today->client_id);
        $this->assertNull($today->schedule_id);

        $client = $this->client('Pak Andi');
        $schedule = Schedule::factory()->create(['client_id' => $client->id]);

        $linked = $writer->createFromBot(
            $this->draft([
                'amount' => 200_000,
                'category' => 'sparepart',
                'item_name' => 'ssd',
                'client_id' => null,
                'schedule_id' => $schedule->id,
                'tanggal_wib' => '2026-12-22',
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );

        $this->assertSame($client->id, $linked->client_id);
        $this->assertSame($schedule->id, $linked->schedule_id);
        $this->assertSame('2026-12-22', $linked->spent_on->toDateString());

        $this->expectException(InvalidArgumentException::class);
        $writer->createFromBot(
            $this->draft([
                'amount' => 10_000,
                'category' => 'lain-lain',
                'client_id' => 999999,
                'tanggal_wib' => '2026-12-22',
            ]),
            'sudah_dibayar',
            'bot',
            $this->parseResult(),
            '1001',
        );
    }

    public function test_same_parse_result_id_creates_only_one_expense(): void
    {
        $parseResultId = $this->parseResult();
        $writer = app(ExpenseWriter::class);
        $draft = $this->draft([
            'amount' => 250_000,
            'category' => 'sparepart',
            'item_name' => 'ram',
            'tanggal_wib' => '2026-12-23',
        ]);

        $first = $writer->createFromBot($draft, 'sudah_dibayar', 'bot', $parseResultId, '1001');
        $second = $writer->createFromBot($draft, 'sudah_dibayar', 'bot', $parseResultId, '1001');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Expense::query()->count());
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'expense')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'expense')->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function draft(array $overrides = []): ExpenseDraft
    {
        return ExpenseDraft::fromArray(array_replace([
            'jenis' => 'pengeluaran',
            'client_id' => null,
            'contact_id' => null,
            'amount' => 250_000,
            'category' => 'lain-lain',
            'item_name' => null,
            'supplier' => null,
            'payment_status' => null,
            'tanggal_wib' => '2026-12-23',
            'catatan' => null,
        ], $overrides));
    }

    private function client(string $name): Client
    {
        return Client::query()->create([
            'type' => 'perorangan',
            'name' => $name,
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);
    }

    private function parseResult(): int
    {
        static $sequence = 1;
        $updateId = 710000 + $sequence;
        $messageId = DB::table('pesan_masuk')->insertGetId([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => $sequence,
            'status' => 'selesai',
            'attempts' => 0,
            'available_at' => now(),
            'received_at' => now(),
        ]);
        $sequence++;

        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now(),
        ]);
    }
}
