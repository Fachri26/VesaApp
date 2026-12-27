<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\CashReportRequest;
use App\Policies\CashReportPolicy;
use App\Services\Audit\AuditLogger;
use App\Services\Reports\CashReportExporter;
use App\Services\Reports\CashReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CashReportController extends Controller
{
    public function __construct(
        private readonly CashReportService $reports,
        private readonly CashReportExporter $exporter,
        private readonly AuditLogger $audit,
    ) {}

    public function index(CashReportRequest $request): Response
    {
        Gate::authorize('view', CashReportPolicy::class);

        [$year, $month, $bulan] = $this->parseMonth((string) $request->validated('bulan'));
        $report = $this->reports->month($year, $month);
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta');

        return Inertia::render('CashReport/Index', [
            'bulan' => $bulan,
            'prevBulan' => $start->subMonth()->format('Y-m'),
            'nextBulan' => $start->addMonth()->format('Y-m'),
            'report' => $report->toArray(),
        ]);
    }

    public function exportCsv(CashReportRequest $request): HttpResponse
    {
        Gate::authorize('export', CashReportPolicy::class);

        $format = (string) ($request->validated('format') ?? 'csv');

        if ($format === 'xlsx') {
            return $this->exportXlsx($request);
        }

        [$year, $month, $bulan] = $this->parseMonth((string) $request->validated('bulan'));
        $report = $this->reports->month($year, $month);
        $rows = $this->reports->exportRows($year, $month);
        $content = $this->exporter->csv($report, $rows);

        $this->audit->log(
            (string) $request->user()->email,
            'cash_report_exported',
            ['bulan' => $bulan, 'format' => 'csv', 'row_count' => count($rows)],
        );

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="rekap-kas-'.$bulan.'.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportXlsx(CashReportRequest $request): HttpResponse
    {
        Gate::authorize('export', CashReportPolicy::class);

        [$year, $month, $bulan] = $this->parseMonth((string) $request->validated('bulan'));
        $report = $this->reports->month($year, $month);
        $rows = $this->reports->exportRows($year, $month);
        $content = $this->exporter->xlsx($report, $rows);

        $this->audit->log(
            (string) $request->user()->email,
            'cash_report_exported',
            ['bulan' => $bulan, 'format' => 'xlsx', 'row_count' => count($rows)],
        );

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="rekap-kas-'.$bulan.'.xlsx"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private function parseMonth(string $bulan): array
    {
        [$year, $month] = array_map('intval', explode('-', $bulan));

        return [$year, $month, sprintf('%04d-%02d', $year, $month)];
    }
}
