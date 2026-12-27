<?php

namespace App\Http\Controllers\Web;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Schedule;
use App\Policies\DashboardPolicy;
use App\Services\Reports\PendingEntriesCounter;
use App\Services\Reports\ReceivableRow;
use App\Services\Reports\ReceivableService;
use App\Support\Wib;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private readonly ReceivableService $receivables,
        private readonly PendingEntriesCounter $pendingCounter,
    ) {}

    public function index(): Response
    {
        Gate::authorize('view', DashboardPolicy::class);

        $today = Wib::today();
        $startUtc = Wib::toUtc($today);
        $endUtc = Wib::toUtc($today->addDay());

        $schedules = Schedule::query()
            ->with('client:id,name')
            ->whereNull('deleted_at')
            ->where('status', '!=', ScheduleStatus::Dibatalkan->value)
            ->where('starts_at', '>=', $startUtc)
            ->where('starts_at', '<', $endUtc)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->map(static function (Schedule $schedule): array {
                $jobType = $schedule->job_type?->value ?? (string) $schedule->job_type;
                $status = $schedule->status?->value ?? (string) $schedule->status;
                $jobLabels = [
                    'laptop_komputer' => 'Laptop dan komputer',
                    'cctv' => 'CCTV',
                    'listrik_jaringan' => 'Listrik dan jaringan',
                    'lainnya' => 'Lainnya',
                ];
                $statusLabels = [
                    'terjadwal' => 'Terjadwal',
                    'tentatif' => 'Tentatif',
                    'menunggu_konfirmasi' => 'Menunggu konfirmasi',
                    'selesai' => 'Selesai',
                    'dibatalkan' => 'Dibatalkan',
                    'belum_sepakat' => 'Belum sepakat',
                ];

                return [
                    'id' => (int) $schedule->id,
                    'code' => $schedule->code,
                    'starts_at' => $schedule->starts_at?->toIso8601String(),
                    'job_type' => $jobType,
                    'job_type_label' => $jobLabels[$jobType] ?? $jobType,
                    'status' => $status,
                    'status_label' => $statusLabels[$status] ?? $status,
                    'client_name' => $schedule->client?->name,
                    'location' => $schedule->location,
                    'problem' => $schedule->problem,
                ];
            })
            ->all();

        $pending = $this->pendingCounter->counts();

        $overdueRows = $this->receivables->overdue();
        $overdueTotal = array_sum(array_map(
            static fn (ReceivableRow $row): int => $row->remaining,
            $overdueRows,
        ));
        $overdue = array_map(
            static fn (ReceivableRow $row): array => $row->toArray(),
            $overdueRows,
        );

        $debtRow = DB::selectOne(
            'SELECT COALESCE(SUM(amount), 0) AS total, COUNT(*) AS count
               FROM expenses
              WHERE paid_on IS NULL AND deleted_at IS NULL',
        );

        $debtItems = Expense::query()
            ->whereNull('paid_on')
            ->whereNull('deleted_at')
            ->orderByDesc('spent_on')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['id', 'supplier', 'item_name', 'spent_on', 'amount'])
            ->map(static fn (Expense $expense): array => [
                'id' => (int) $expense->id,
                'supplier' => $expense->supplier,
                'item_name' => $expense->item_name,
                'spent_on' => $expense->spent_on?->toDateString(),
                'amount' => (string) (int) $expense->amount,
            ])
            ->all();

        return Inertia::render('Beranda', [
            'today' => $today->toDateString(),
            'schedules' => $schedules,
            'pending' => $pending,
            'overdue' => $overdue,
            'overdue_summary' => [
                'total' => (string) $overdueTotal,
                'count' => count($overdue),
                'max_days_overdue' => (int) max(array_map(
                    static fn (ReceivableRow $row): int => $row->daysOverdue,
                    $overdueRows,
                ) ?: [0]),
            ],
            'supplier_debt' => [
                'total' => (string) (int) $debtRow->total,
                'count' => (int) $debtRow->count,
                'items' => $debtItems,
            ],
        ]);
    }
}
