<?php

namespace App\Services\Reports;

use App\Models\Client;
use App\Services\Clients\ClientMergeService;
use App\Services\Documents\DocumentDates;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ReceivableService
{
    public const STATUSES = ['Terkirim', 'Menunggu Cair', 'Dibayar sebagian'];

    public const BUCKETS = [
        DocumentDates::AGING_0_7,
        DocumentDates::AGING_8_30,
        DocumentDates::AGING_OVER_30,
    ];

    private ?CarbonImmutable $today = null;

    /**
     * @var array<string, list<ReceivableRow>>
     */
    private array $rowCache = [];

    public function __construct(
        private readonly DocumentDates $dates,
        private readonly ClientMergeService $merges,
    ) {}

    /**
     * @param  array{bucket?: string, status?: string, search?: string, client_id?: int|null, page?: int, per_page?: int}  $filters
     * @return LengthAwarePaginator<int, ReceivableRow>
     */
    public function invoices(?int $clientId = null, array $filters = []): LengthAwarePaginator
    {
        $targetClientId = $clientId ?? (isset($filters['client_id']) && is_numeric($filters['client_id'])
            ? (int) $filters['client_id']
            : null);

        $rows = $this->rows($targetClientId !== null ? [$targetClientId] : null, (string) ($filters['search'] ?? ''));

        $bucket = (string) ($filters['bucket'] ?? 'semua');
        if ($bucket !== 'semua' && in_array($bucket, self::BUCKETS, true)) {
            $rows = array_values(array_filter($rows, static fn (ReceivableRow $row): bool => $row->bucket === $bucket));
        }

        $status = (string) ($filters['status'] ?? 'semua');
        if ($status !== 'semua' && in_array($status, self::STATUSES, true)) {
            $rows = array_values(array_filter($rows, static fn (ReceivableRow $row): bool => $row->status === $status));
        }

        $rows = $this->sortDefault($rows);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = count($rows);
        $items = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /**
     * @return array{
     *     total: int,
     *     count: int,
     *     overdue_total: int,
     *     overdue_count: int
     * }
     */
    public function summary(): array
    {
        $rows = $this->rows();

        $total = 0;
        $overdueTotal = 0;
        $overdueCount = 0;

        foreach ($rows as $row) {
            $total += $row->remaining;

            if ($row->daysOverdue > 0) {
                $overdueTotal += $row->remaining;
                $overdueCount++;
            }
        }

        return [
            'total' => $total,
            'count' => count($rows),
            'overdue_total' => $overdueTotal,
            'overdue_count' => $overdueCount,
        ];
    }

    /**
     * @return array<string, array{total: int, count: int}>
     */
    public function agingBuckets(): array
    {
        $buckets = [];

        foreach (self::BUCKETS as $key) {
            $buckets[$key] = ['total' => 0, 'count' => 0];
        }

        foreach ($this->rows() as $row) {
            $buckets[$row->bucket]['total'] += $row->remaining;
            $buckets[$row->bucket]['count']++;
        }

        return $buckets;
    }

    /**
     * @return list<ReceivableRow>
     */
    public function forClient(int $clientId): array
    {
        $client = Client::query()->find($clientId);

        if (! $client instanceof Client) {
            return [];
        }

        $ids = $this->merges->historyClientIds($client);

        return $this->sortDefault($this->rows($ids));
    }

    /**
     * @return list<ReceivableRow>
     */
    public function overdue(): array
    {
        $rows = array_values(array_filter(
            $this->rows(),
            static fn (ReceivableRow $row): bool => $row->daysOverdue > 0,
        ));

        usort($rows, static function (ReceivableRow $a, ReceivableRow $b): int {
            return [$a->dueOn ?? '9999-12-31', $a->documentId] <=> [$b->dueOn ?? '9999-12-31', $b->documentId];
        });

        return $rows;
    }

    /**
     * @param  list<int>|null  $clientIds
     * @return list<ReceivableRow>
     */
    private function rows(?array $clientIds = null, string $search = ''): array
    {
        $search = trim($search);
        $cacheKey = ($clientIds === null ? '*' : implode(',', $clientIds)).'|'.$search;

        if (isset($this->rowCache[$cacheKey])) {
            return $this->rowCache[$cacheKey];
        }

        $placeholders = implode(', ', array_fill(0, count(self::STATUSES), '?'));

        $sql = "SELECT
                    d.id AS document_id,
                    d.number,
                    c.name AS client_name,
                    d.subject,
                    d.issued_on,
                    d.due_on,
                    d.total,
                    d.status,
                    COALESCE(p.paid, 0) AS paid
                FROM documents d
                LEFT JOIN clients c ON c.id = d.client_id
                LEFT JOIN (
                    SELECT invoice_id,
                           SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END) AS paid
                      FROM payments
                     GROUP BY invoice_id
                ) p ON p.invoice_id = d.id
                WHERE d.type = 'invoice'
                  AND d.status IN ({$placeholders})";

        $bindings = self::STATUSES;

        if ($clientIds !== null) {
            if ($clientIds === []) {
                return $this->rowCache[$cacheKey] = [];
            }

            $clientPlaceholders = implode(', ', array_fill(0, count($clientIds), '?'));
            $sql .= " AND d.client_id IN ({$clientPlaceholders})";
            $bindings = array_merge($bindings, $clientIds);
        }

        if ($search !== '') {
            $escaped = '%'.addcslashes($search, '\\%_').'%';
            $sql .= " AND (d.number ILIKE ? ESCAPE '\\' OR c.name ILIKE ? ESCAPE '\\' OR d.subject ILIKE ? ESCAPE '\\')";
            $bindings = array_merge($bindings, [$escaped, $escaped, $escaped]);
        }

        $sql .= ' ORDER BY d.id';

        $today = $this->today();

        return $this->rowCache[$cacheKey] = array_map(function (object $row) use ($today): ReceivableRow {
            $issued = $row->issued_on !== null
                ? CarbonImmutable::parse((string) $row->issued_on, DocumentDates::TIMEZONE)->startOfDay()
                : null;
            $due = $row->due_on !== null
                ? CarbonImmutable::parse((string) $row->due_on, DocumentDates::TIMEZONE)->startOfDay()
                : null;

            $ageDays = $issued !== null ? (int) $issued->diffInDays($today, false) : 0;
            $bucket = $issued !== null
                ? $this->dates->agingBucket($issued, $today)
                : DocumentDates::AGING_0_7;
            $daysOverdue = $due !== null ? max((int) $due->diffInDays($today, false), 0) : 0;

            $total = (int) $row->total;
            $paid = (int) $row->paid;

            return new ReceivableRow(
                documentId: (int) $row->document_id,
                number: $row->number !== null ? (string) $row->number : null,
                clientName: $row->client_name !== null ? (string) $row->client_name : null,
                subject: $row->subject !== null ? (string) $row->subject : null,
                issuedOn: $issued?->toDateString(),
                dueOn: $due?->toDateString(),
                total: $total,
                paid: $paid,
                remaining: max($total - $paid, 0),
                credit: max($paid - $total, 0),
                ageDays: $ageDays,
                bucket: $bucket,
                daysOverdue: $daysOverdue,
                status: (string) $row->status,
            );
        }, DB::select($sql, $bindings));
    }

    /**
     * Urutan default: kelompok umur terbesar lebih dulu, lalu jatuh tempo terlama.
     *
     * @param  list<ReceivableRow>  $rows
     * @return list<ReceivableRow>
     */
    private function sortDefault(array $rows): array
    {
        $rank = [
            DocumentDates::AGING_OVER_30 => 3,
            DocumentDates::AGING_8_30 => 2,
            DocumentDates::AGING_0_7 => 1,
        ];

        usort($rows, static function (ReceivableRow $a, ReceivableRow $b) use ($rank): int {
            return [
                -($rank[$a->bucket] ?? 0),
                $a->dueOn ?? '9999-12-31',
                $a->documentId,
            ] <=> [
                -($rank[$b->bucket] ?? 0),
                $b->dueOn ?? '9999-12-31',
                $b->documentId,
            ];
        });

        return array_values($rows);
    }

    private function today(): CarbonImmutable
    {
        if ($this->today === null) {
            $this->today = CarbonImmutable::now(DocumentDates::TIMEZONE)->startOfDay();
        }

        return $this->today;
    }
}
