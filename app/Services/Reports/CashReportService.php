<?php

namespace App\Services\Reports;

use App\Services\Documents\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CashReportService
{
    private const MONTH_LABELS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public function __construct(
        private readonly PendingEntriesCounter $pendingCounter,
    ) {}

    public function month(int $year, int $month): CashReport
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $end = $start->addMonth()->subDay()->toDateString();
        $startDate = $start->toDateString();

        $paymentRow = DB::selectOne(
            'SELECT
                COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NULL), 0) AS gross_in,
                COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NOT NULL), 0) AS reversed,
                COUNT(*) FILTER (WHERE reversal_of_id IS NULL) AS payment_count
             FROM payments
             WHERE paid_on BETWEEN ? AND ?',
            [$startDate, $end],
        );

        $expenseRow = DB::selectOne(
            'SELECT COALESCE(SUM(amount), 0) AS total, COUNT(*) AS expense_count
             FROM expenses
             WHERE deleted_at IS NULL AND paid_on IS NOT NULL AND paid_on BETWEEN ? AND ?',
            [$startDate, $end],
        );

        $income = (int) $paymentRow->gross_in - (int) $paymentRow->reversed;
        $expense = (int) $expenseRow->total;

        return new CashReport(
            year: $year,
            month: $month,
            label: self::MONTH_LABELS[$month].' '.$year,
            income: $income,
            expense: $expense,
            net: $income - $expense,
            paymentCount: (int) $paymentRow->payment_count,
            expenseCount: (int) $expenseRow->expense_count,
            daily: $this->dailySeries($year, $month),
            categories: $this->byCategory($year, $month, $expense),
            incomeSources: $this->incomeSources($year, $month),
            pending: $this->pendingCounter->counts(),
        );
    }

    /**
     * @return list<array{day: int, date: string, income: int, expense: int}>
     */
    public function dailySeries(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $startDate = $start->toDateString();
        $endDate = $start->addMonth()->subDay()->toDateString();
        $daysInMonth = $start->daysInMonth;

        $paymentRows = DB::select(
            'SELECT EXTRACT(DAY FROM paid_on)::int AS day,
                COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NULL), 0)
                - COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NOT NULL), 0) AS income
             FROM payments
             WHERE paid_on BETWEEN ? AND ?
             GROUP BY paid_on',
            [$startDate, $endDate],
        );

        $expenseRows = DB::select(
            'SELECT EXTRACT(DAY FROM paid_on)::int AS day, COALESCE(SUM(amount), 0) AS expense
             FROM expenses
             WHERE deleted_at IS NULL AND paid_on IS NOT NULL AND paid_on BETWEEN ? AND ?
             GROUP BY paid_on',
            [$startDate, $endDate],
        );

        $incomeByDay = [];
        foreach ($paymentRows as $row) {
            $incomeByDay[(int) $row->day] = (int) $row->income;
        }

        $expenseByDay = [];
        foreach ($expenseRows as $row) {
            $expenseByDay[(int) $row->day] = (int) $row->expense;
        }

        $series = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $series[] = [
                'day' => $day,
                'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
                'income' => $incomeByDay[$day] ?? 0,
                'expense' => $expenseByDay[$day] ?? 0,
            ];
        }

        return $series;
    }

    /**
     * @return list<array{name: string, total: int, percentage: string}>
     */
    public function byCategory(int $year, int $month, ?int $expenseTotal = null): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $startDate = $start->toDateString();
        $endDate = $start->addMonth()->subDay()->toDateString();

        $rows = DB::select(
            'SELECT c.name AS name, SUM(e.amount) AS total
             FROM expenses e
             INNER JOIN expense_categories c ON c.id = e.category_id
             WHERE e.deleted_at IS NULL AND e.paid_on IS NOT NULL AND e.paid_on BETWEEN ? AND ?
             GROUP BY c.id, c.name
             ORDER BY SUM(e.amount) DESC, c.name ASC',
            [$startDate, $endDate],
        );

        $total = $expenseTotal ?? array_sum(array_map(static fn (object $row): int => (int) $row->total, $rows));

        return array_map(function (object $row) use ($total): array {
            $amount = (int) $row->total;

            return [
                'name' => (string) $row->name,
                'total' => $amount,
                'percentage' => $this->percent($amount, $total),
            ];
        }, $rows);
    }

    /**
     * @return list<array{key: string, label: string, amount: int}>
     */
    public function incomeSources(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $startDate = $start->toDateString();
        $endDate = $start->addMonth()->subDay()->toDateString();

        $row = DB::selectOne(
            'SELECT
                COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NULL AND invoice_id IS NOT NULL), 0)
                - COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NOT NULL AND invoice_id IS NOT NULL), 0) AS invoice_amount,
                COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NULL AND invoice_id IS NULL), 0)
                - COALESCE(SUM(amount) FILTER (WHERE reversal_of_id IS NOT NULL AND invoice_id IS NULL), 0) AS direct_amount
             FROM payments
             WHERE paid_on BETWEEN ? AND ?',
            [$startDate, $endDate],
        );

        return [
            ['key' => 'invoice', 'label' => 'Dari invoice', 'amount' => (int) $row->invoice_amount],
            ['key' => 'langsung', 'label' => 'Penjualan langsung', 'amount' => (int) $row->direct_amount],
        ];
    }

    /**
     * Baris rincian untuk ekspor CSV/XLSX.
     *
     * @return list<array{tanggal: string, jenis: string, keterangan: string, kategori_atau_metode: string, referensi: string, nominal: int}>
     */
    public function exportRows(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $startDate = $start->toDateString();
        $endDate = $start->addMonth()->subDay()->toDateString();

        $payments = DB::table('payments as p')
            ->leftJoin('documents as d', 'd.id', '=', 'p.invoice_id')
            ->leftJoin('clients as c', 'c.id', '=', 'd.client_id')
            ->whereBetween('p.paid_on', [$startDate, $endDate])
            ->orderBy('p.paid_on')
            ->orderBy('p.id')
            ->get([
                'p.id',
                'p.invoice_id',
                'p.reversal_of_id',
                'p.paid_on',
                'p.amount',
                'p.method',
                'p.category',
                'p.notes',
                'd.number',
                'c.name as client_name',
            ]);

        $rows = [];

        foreach ($payments as $payment) {
            $isReversal = $payment->reversal_of_id !== null;
            $amount = (int) $payment->amount;
            $number = is_string($payment->number) && $payment->number !== '' ? $payment->number : null;
            $clientName = is_string($payment->client_name) && $payment->client_name !== '' ? $payment->client_name : null;

            if ($isReversal) {
                $description = 'Pembalik pembayaran #'.(int) $payment->reversal_of_id;
            } elseif ($number !== null) {
                $description = 'Pembayaran invoice '.$number.($clientName !== null ? ' - '.$clientName : '');
            } else {
                $description = 'Penjualan langsung';
                $notes = is_string($payment->notes) ? trim($payment->notes) : '';
                if ($notes !== '') {
                    $description .= ' - '.$notes;
                }
            }

            $rows[] = [
                'tanggal' => substr((string) $payment->paid_on, 0, 10),
                'jenis' => 'masuk',
                'keterangan' => $description,
                'kategori_atau_metode' => (string) $payment->method,
                'referensi' => $number ?? 'P-'.(int) $payment->id,
                'nominal' => $isReversal ? -$amount : $amount,
            ];
        }

        $expenses = DB::table('expenses as e')
            ->leftJoin('expense_categories as cat', 'cat.id', '=', 'e.category_id')
            ->leftJoin('clients as c', 'c.id', '=', 'e.client_id')
            ->whereNull('e.deleted_at')
            ->whereNotNull('e.paid_on')
            ->whereBetween('e.paid_on', [$startDate, $endDate])
            ->orderBy('e.paid_on')
            ->orderBy('e.id')
            ->get([
                'e.id',
                'e.code',
                'e.amount',
                'e.paid_on',
                'e.item_name',
                'e.supplier',
                'e.notes',
                'cat.name as category_name',
                'c.name as client_name',
            ]);

        foreach ($expenses as $expense) {
            $parts = [];
            $itemName = is_string($expense->item_name) ? trim($expense->item_name) : '';
            $supplier = is_string($expense->supplier) ? trim($expense->supplier) : '';
            $clientName = is_string($expense->client_name) ? trim($expense->client_name) : '';
            $notes = is_string($expense->notes) ? trim($expense->notes) : '';

            if ($itemName !== '') {
                $parts[] = $itemName;
            }
            if ($supplier !== '') {
                $parts[] = $supplier;
            } elseif ($clientName !== '') {
                $parts[] = $clientName;
            }
            if ($parts === [] && $notes !== '') {
                $parts[] = $notes;
            }
            if ($parts === []) {
                $parts[] = 'Pengeluaran';
            }

            $rows[] = [
                'tanggal' => substr((string) $expense->paid_on, 0, 10),
                'jenis' => 'keluar',
                'keterangan' => implode(' - ', $parts),
                'kategori_atau_metode' => (string) ($expense->category_name ?? '-'),
                'referensi' => (string) $expense->code,
                'nominal' => (int) $expense->amount,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['tanggal'], $a['jenis'] === 'masuk' ? 0 : 1] <=> [$b['tanggal'], $b['jenis'] === 'masuk' ? 0 : 1];
        });

        return $rows;
    }

    private function percent(int $numerator, int $denominator): string
    {
        if ($denominator === 0) {
            return '0.0';
        }

        $scaled = Money::roundHalfUp($numerator * 1000, $denominator);
        $sign = $scaled < 0 ? '-' : '';
        $absolute = abs($scaled);

        return $sign.intdiv($absolute, 10).'.'.($absolute % 10);
    }
}
