<?php

namespace App\Services\Expenses;

use App\Models\Expense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class UnbilledExpenseService
{
    /**
     * Daftar pengeluaran yang belum ditagihkan: kategori sparepart,
     * terhubung ke klien atau jadwal, belum tertaut ke item dokumen, dan
     * tidak dihapus.
     *
     * @param  array{search?: string, client_id?: int|string|null, from?: string, to?: string, ids?: list<int|string>}  $filters
     * @return array{rows: list<array<string, mixed>>, total: int, count: int}
     */
    public function list(array $filters = []): array
    {
        $query = $this->baseQuery();

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

            $query->where(function (Builder $inner) use ($like): void {
                $inner->whereRaw('code ILIKE ?', [$like])
                    ->orWhereRaw('item_name ILIKE ?', [$like])
                    ->orWhereRaw('supplier ILIKE ?', [$like])
                    ->orWhereRaw('notes ILIKE ?', [$like]);
            });
        }

        if (($filters['client_id'] ?? '') !== '' && ($filters['client_id'] ?? null) !== null) {
            $query->where('client_id', (int) $filters['client_id']);
        }

        if (($filters['from'] ?? '') !== '') {
            $query->whereDate('spent_on', '>=', (string) $filters['from']);
        }

        if (($filters['to'] ?? '') !== '') {
            $query->whereDate('spent_on', '<=', (string) $filters['to']);
        }

        if (array_key_exists('ids', $filters)) {
            $ids = $this->normalizeIds((array) $filters['ids']);
            $query->whereIn('id', $ids);
        }

        $total = (int) (clone $query)->reorder()->sum('amount');
        $rows = $query
            ->with([
                'category:id,name',
                'client:id,name',
                'schedule:id,client_id,code',
                'schedule.client:id,name',
            ])
            ->orderByDesc('spent_on')
            ->orderByDesc('id')
            ->get()
            ->map(function (Expense $expense): array {
                $clientId = $expense->client_id ?? $expense->schedule?->client_id;
                $clientName = $expense->client?->name ?? $expense->schedule?->client?->name;

                return [
                    'id' => (int) $expense->id,
                    'code' => $expense->code,
                    'category_id' => (int) $expense->category_id,
                    'category_name' => $expense->category?->name ?? '-',
                    'client_id' => $clientId !== null ? (int) $clientId : null,
                    'client_name' => $clientName,
                    'schedule_id' => $expense->schedule_id,
                    'schedule_code' => $expense->schedule?->code,
                    'amount' => (int) $expense->amount,
                    'spent_on' => $expense->spent_on?->toDateString(),
                    'item_name' => $expense->item_name,
                    'supplier' => $expense->supplier,
                ];
            })
            ->all();

        return [
            'rows' => $rows,
            'total' => $total,
            'count' => count($rows),
        ];
    }

    /**
     * Validasi pengeluaran terpilih dan susun baris item prefill.
     * Nominal beli tidak pernah ikut dikembalikan.
     *
     * @param  array<int, int|string>  $expenseIds
     */
    public function prefillItems(array $expenseIds): PrefillResult
    {
        $ids = $this->normalizeIds($expenseIds);

        if ($ids === []) {
            throw ValidationException::withMessages([
                'expense_ids' => 'Pilih minimal satu pengeluaran yang belum ditagihkan.',
            ]);
        }

        $expenses = Expense::query()
            ->with(['category:id,name', 'schedule:id,client_id'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        if ($expenses->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'expense_ids' => 'Pengeluaran yang dipilih tidak ditemukan atau sudah dihapus.',
            ]);
        }

        $clientId = null;
        $scheduleIds = [];
        $items = [];

        foreach ($ids as $id) {
            /** @var Expense $expense */
            $expense = $expenses->get($id);
            $categoryName = mb_strtolower((string) ($expense->category?->name ?? ''));
            $resolvedClientId = $expense->client_id ?? $expense->schedule?->client_id;

            if ($categoryName !== 'sparepart' || $resolvedClientId === null || $expense->document_item_id !== null) {
                throw ValidationException::withMessages([
                    'expense_ids' => "Pengeluaran {$expense->code} sudah tertaut atau tidak dapat ditagihkan.",
                ]);
            }

            if ($clientId === null) {
                $clientId = (int) $resolvedClientId;
            } elseif ($clientId !== (int) $resolvedClientId) {
                throw ValidationException::withMessages([
                    'expense_ids' => 'Semua pengeluaran terpilih harus milik klien yang sama.',
                ]);
            }

            $scheduleIds[] = $expense->schedule_id !== null ? (int) $expense->schedule_id : null;

            $items[] = [
                'type' => 'sparepart',
                'description' => (string) ($expense->item_name ?? $expense->code),
                'qty' => '1',
                'unit' => 'pcs',
                'unit_price' => '',
                'expense_ids' => [$id],
            ];
        }

        $uniqueSchedules = array_values(array_unique(array_filter(
            $scheduleIds,
            static fn (?int $value): bool => $value !== null,
        )));

        $scheduleId = count($uniqueSchedules) === 1 && ! in_array(null, $scheduleIds, true)
            ? (int) $uniqueSchedules[0]
            : null;

        return new PrefillResult((int) $clientId, $scheduleId, $items);
    }

    private function baseQuery(): Builder
    {
        return Expense::query()
            ->whereHas('category', fn (Builder $category) => $category->whereRaw('LOWER(name) = ?', ['sparepart']))
            ->where(function (Builder $inner): void {
                $inner->whereNotNull('client_id')->orWhereHas('schedule');
            })
            ->whereNull('document_item_id');
    }

    /**
     * @param  array<int, int|string>  $values
     * @return list<int>
     */
    private function normalizeIds(array $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
                $id = (int) $value;

                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
