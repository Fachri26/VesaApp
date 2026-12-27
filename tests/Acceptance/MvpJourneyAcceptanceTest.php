<?php

namespace Tests\Acceptance;

use App\Models\Document;
use App\Models\Expense;
use App\Models\Payment;
use App\Support\Wib;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class MvpJourneyAcceptanceTest extends AcceptanceTestCase
{
    public function test_jalur_mvp_dari_bot_hingga_dokumen_pembayaran_dan_laporan(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->flushRouteControllers();
        $this->activeTelegramUser(1001);

        $admin = $this->admin();
        $client = $this->client('Bu Contoh');
        $this->bindRenderer();

        $scheduleRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule, $scheduleMessage] = $this->createScheduleViaMessage(
            $scheduleRaw,
            $this->scheduleEntry([
                'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
            ]),
            201,
        );

        $this->assertSame('selesai', $scheduleMessage->status->value);
        $this->assertSame('J-1', $schedule->code);
        $this->assertSame((int) $client->id, (int) $schedule->client_id);
        $this->assertSame('terjadwal', $schedule->status->value);
        $this->assertSame('2026-12-28 10:00', Wib::fromUtc($schedule->starts_at)->format('Y-m-d H:i'));

        $expenseRaw = '[27/12, 09:05] Teknisi: beli ram 250rb buat Bu Contoh';
        [$expense, $expenseMessage] = $this->createExpenseViaMessage(
            $expenseRaw,
            $this->expenseEntry([
                'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'RAM 8GB',
                'status_bayar' => 'sudah',
            ]),
            202,
        );

        $this->assertSame('selesai', $expenseMessage->status->value);
        $this->assertMatchesRegularExpression('/^P-\d+$/', (string) $expense->code);
        $this->assertSame(250_000, (int) $expense->amount);
        $this->assertSame('2026-12-27', $expense->spent_on?->toDateString());
        $this->assertSame('2026-12-27', $expense->paid_on?->toDateString());
        $this->assertSame('sudah_dibayar', $expense->status->value);
        $this->assertSame((int) $client->id, (int) $expense->client_id);
        $this->assertSame(1, Expense::query()->count());

        $this->failedMessage('Pesan gagal tanpa header', ['message_id' => 701]);

        $this->actingAs($admin)
            ->get('/beranda')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Beranda')
                    ->where('today', '2026-12-27')
                    ->where('supplier_debt.total', '0');
            });

        $this->actingAs($admin)
            ->get('/jadwal?date=2026-12-28')
            ->assertOk()
            ->assertInertia(function ($page) use ($schedule): void {
                $page->component('Schedules/Index')
                    ->where('schedules.0.code', $schedule->code);
            });

        $this->actingAs($admin)
            ->get('/pengeluaran')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Expenses/Index')
                    ->where('total', '250000');
            });

        $this->actingAs($admin)
            ->get('/perlu-ditinjau?tab=pesan_gagal')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Review/Index')
                    ->where('tab', 'pesan_gagal')
                    ->where('counts.pesan_gagal', 1);
            });

        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->assertSame(575_000, (int) $invoice->total);

        $this->finalizeInvoice($invoice, $admin);
        $this->assertSame('Terkirim', $invoice->status->value);
        $this->assertSame('001/VC/XII/2026', $invoice->number);

        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-18',
            'amount' => '200000',
            'method' => 'transfer',
        ])->assertRedirect();

        $this->assertSame('Dibayar sebagian', $invoice->fresh()->status->value);

        $this->postPayment($admin, $invoice, [
            'paid_on' => '2026-12-25',
            'amount' => '375000',
            'method' => 'tunai',
        ])->assertRedirect();

        $this->assertSame('Lunas', $invoice->fresh()->status->value);

        $settlement = Payment::query()->where('amount', 375_000)->firstOrFail();

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/kwitansi-dari-pembayaran", [
            'invoice_id' => $invoice->id,
            'payment_ids' => [$settlement->id],
            'issued_on' => '2026-12-26',
            'subject' => 'Pelunasan pembayaran invoice',
        ])->assertRedirect();

        $receipt = Document::query()->where('type', 'receipt')->latest('id')->firstOrFail();
        $this->assertSame(375_000, (int) $receipt->total);

        $this->actingAs($admin)
            ->post("/dokumen/kwitansi/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");

        $receipt->refresh();
        $this->assertSame('Terbit', $receipt->status->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);
        $this->assertSame(2, DB::table('payments')->count());

        $this->actingAs($admin)
            ->get('/rekap-kas?bulan=2026-12')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('CashReport/Index')
                    ->where('report.income', '575000')
                    ->where('report.expense', '250000')
                    ->where('report.net', '325000')
                    ->where('report.payment_count', 2)
                    ->where('report.expense_count', 1);
            });

        $this->actingAs($admin)
            ->get('/piutang')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Receivables/Index')
                    ->where('summary.count', 0)
                    ->where('summary.total', '0');
            });

        $firstPdf = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/pdf")->assertOk();
        $secondPdf = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $firstPdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $firstPdf->streamedContent());
        $this->assertSame($firstPdf->streamedContent(), $secondPdf->streamedContent());
    }
}
