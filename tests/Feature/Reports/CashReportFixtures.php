<?php

namespace Tests\Feature\Reports;

use App\Enums\ExpenseStatus;
use App\Enums\MessageStatus;
use App\Models\Client;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncomingMessage;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait CashReportFixtures
{
    /**
     * @return array{
     *     admin: User,
     *     categories: array{0: ExpenseCategory, 1: ExpenseCategory},
     *     expenses: array{0: Expense, 1: Expense, 2: Expense},
     *     payments: array{0: Payment, 1: Payment, 2: Payment, 3: Payment, 4: Payment},
     *     reversal: int
     * }
     */
    protected function seedDecemberCash(): array
    {
        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klien Kas']);
        $invoice = Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-001/VC/XII/2026',
            'total' => 1000000,
            'issued_on' => '2026-12-10',
            'due_on' => '2026-12-17',
        ]);

        $paymentA = Payment::factory()->forInvoice($invoice)->create([
            'paid_on' => '2026-12-18',
            'amount' => 200000,
            'method' => 'transfer',
        ]);
        $paymentB = Payment::factory()->forInvoice($invoice)->create([
            'paid_on' => '2026-12-20',
            'amount' => 375000,
            'method' => 'transfer',
        ]);
        $direct = Payment::factory()->create([
            'paid_on' => '2026-12-05',
            'amount' => 150000,
            'method' => 'tunai',
            'category' => 'penjualan_langsung',
            'notes' => 'Servis speaker',
        ]);
        $november = Payment::factory()->create([
            'paid_on' => '2026-11-25',
            'amount' => 50000,
            'method' => 'tunai',
            'category' => 'penjualan_langsung',
        ]);
        $reversalId = $this->insertReversal($november, '2026-12-22');

        $jaringan = ExpenseCategory::factory()->create(['name' => 'Jaringan']);
        $listrik = ExpenseCategory::factory()->create(['name' => 'Listrik']);

        $expenseA = Expense::factory()->create([
            'category_id' => $jaringan->id,
            'amount' => 100000,
            'spent_on' => '2026-12-02',
            'paid_on' => '2026-12-10',
            'item_name' => '=SUM(A1)',
            'supplier' => 'Toko Kabel',
        ]);
        $expenseB = Expense::factory()->create([
            'category_id' => $listrik->id,
            'amount' => 90000,
            'spent_on' => '2026-12-03',
            'paid_on' => '2026-12-15',
            'item_name' => 'Token listrik',
        ]);
        $debt = Expense::factory()->belumDibayar()->create([
            'category_id' => $jaringan->id,
            'amount' => 60000,
            'spent_on' => '2026-12-04',
            'item_name' => 'Utang kabel',
        ]);

        // Entri belum dihitung: 1 pengeluaran menunggu konfirmasi, 1 bentrok terbuka, 1 pesan gagal.
        Expense::factory()->create([
            'category_id' => $jaringan->id,
            'amount' => 70000,
            'spent_on' => '2026-12-06',
            'paid_on' => null,
            'status' => ExpenseStatus::MenungguKonfirmasi->value,
            'item_name' => 'Menunggu konfirmasi',
        ]);

        DB::table('conflict_cases')->insert([
            'kind' => 'K6',
            'entry_type' => 'expense',
            'entry_id' => $expenseA->id,
            'chosen_option' => null,
            'created_at' => now('UTC'),
        ]);
        DB::table('conflict_cases')->insert([
            'kind' => 'K3',
            'entry_type' => 'expense',
            'entry_id' => $expenseB->id,
            'chosen_option' => null,
            'created_at' => now('UTC'),
        ]);

        IncomingMessage::query()->create([
            'update_id' => 9001,
            'update_type' => 'message',
            'telegram_id' => 12345,
            'chat_id' => 12345,
            'raw_text' => 'pesan gagal',
            'status' => MessageStatus::Gagal->value,
            'attempts' => 1,
            'received_at' => now('UTC'),
        ]);
        IncomingMessage::query()->create([
            'update_id' => 9002,
            'update_type' => 'message',
            'telegram_id' => 12345,
            'chat_id' => 12345,
            'raw_text' => 'pesan selesai',
            'status' => MessageStatus::Selesai->value,
            'attempts' => 1,
            'received_at' => now('UTC'),
        ]);

        return [
            'admin' => $admin,
            'categories' => [$jaringan, $listrik],
            'expenses' => [$expenseA, $expenseB, $debt],
            'payments' => [$paymentA, $paymentB, $direct, $november, Payment::query()->findOrFail($reversalId)],
            'reversal' => $reversalId,
        ];
    }

    protected function insertReversal(Payment $original, string $paidOn): int
    {
        DB::selectOne(
            "SELECT public.fn_document_add_grant(?, 'pembayaran', ?, ?)",
            [$original->invoice_id, 'uji@contoh.test', 'uji pembalik'],
        );

        return (int) DB::table('payments')->insertGetId([
            'invoice_id' => $original->invoice_id,
            'reversal_of_id' => $original->id,
            'paid_on' => $paidOn,
            'amount' => $original->amount,
            'method' => $original->method,
            'category' => $original->category,
            'notes' => 'Pembalik uji',
            'is_overpayment' => false,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }
}
