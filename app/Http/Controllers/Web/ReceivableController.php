<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Policies\ReceivablePolicy;
use App\Services\Documents\DocumentDates;
use App\Services\Reports\ReceivableRow;
use App\Services\Reports\ReceivableService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ReceivableController extends Controller
{
    public function __construct(
        private readonly ReceivableService $receivables,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ReceivablePolicy::class);

        $bucket = (string) $request->query('bucket', 'semua');
        if ($bucket !== 'semua' && ! in_array($bucket, ReceivableService::BUCKETS, true)) {
            $bucket = 'semua';
        }

        $status = (string) $request->query('status', 'semua');
        if ($status !== 'semua' && ! in_array($status, ReceivableService::STATUSES, true)) {
            $status = 'semua';
        }

        $clientId = $request->query('client_id');
        $clientId = is_numeric($clientId) && (int) $clientId > 0 ? (int) $clientId : null;
        $search = trim((string) $request->query('search', ''));
        $page = max(1, (int) $request->query('page', 1));

        $filters = [
            'bucket' => $bucket,
            'status' => $status,
            'client_id' => $clientId,
            'search' => $search,
            'page' => $page,
        ];

        $paginator = $this->receivables->invoices(null, $filters);
        $summary = $this->receivables->summary();
        $buckets = $this->receivables->agingBuckets();

        return Inertia::render('Receivables/Index', [
            'filters' => $filters,
            'summary' => [
                'total' => (string) $summary['total'],
                'count' => $summary['count'],
                'overdue_total' => (string) $summary['overdue_total'],
                'overdue_count' => $summary['overdue_count'],
                'buckets' => array_map(
                    static fn (array $bucketData): array => [
                        'total' => (string) $bucketData['total'],
                        'count' => $bucketData['count'],
                    ],
                    $buckets,
                ),
            ],
            'rows' => [
                'data' => array_map(
                    static fn (ReceivableRow $row): array => $row->toArray(),
                    $paginator->items(),
                ),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'clients' => Client::query()
                ->whereNull('archived_at')
                ->whereNull('merged_into_id')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Client $client): array => [
                    'id' => (int) $client->id,
                    'name' => (string) $client->name,
                ])
                ->all(),
            'bucketLabels' => [
                DocumentDates::AGING_0_7 => '0-7 hari',
                DocumentDates::AGING_8_30 => '8-30 hari',
                DocumentDates::AGING_OVER_30 => 'di atas 30 hari',
            ],
        ]);
    }
}
