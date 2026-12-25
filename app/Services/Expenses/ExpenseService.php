<?php

namespace App\Services\Expenses;

use App\Enums\EntryType;
use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryWriter;
use App\Services\Entries\ReferencedEntryGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseService
{
    public function __construct(
        private readonly EntryWriter $writer,
        private readonly AuditLogger $audit,
        private readonly ReferencedEntryGuard $guard,
    ) {}

    /**
     * @param  array{tab?: string, search?: string, from?: string, to?: string, category_id?: int|string|null, client_id?: int|string|null, status?: string}  $filters
     * @return array{paginator: LengthAwarePaginator, total: int, counts: array{semua: int, belum_ditagihkan: int, utang: int}}
     */
    public function searchExpenses(array $filters, int $perPage = 15): array
    {
        $tab = (string) ($filters['tab'] ?? 'semua');

        $query = Expense::query()
            ->with([
                'category:id,name',
                'client:id,name',
                'schedule:id,client_id,code',
                'schedule.client:id,name',
            ])
            ->when($tab !== 'semua', fn (Builder $builder) => $this->applyTab($builder, $tab))
            ->when(($filters['from'] ?? '') !== '', fn (Builder $builder) => $builder->whereDate('spent_on', '>=', $filters['from']))
            ->when(($filters['to'] ?? '') !== '', fn (Builder $builder) => $builder->whereDate('spent_on', '<=', $filters['to']))
            ->when(($filters['category_id'] ?? '') !== '' && ($filters['category_id'] ?? null) !== null, fn (Builder $builder) => $builder->where('category_id', (int) $filters['category_id']))
            ->when(($filters['client_id'] ?? '') !== '' && ($filters['client_id'] ?? null) !== null, fn (Builder $builder) => $builder->where('client_id', (int) $filters['client_id']))
            ->when(($filters['status'] ?? 'semua') !== 'semua' && ($filters['status'] ?? '') !== '', fn (Builder $builder) => $builder->where('status', $filters['status']));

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

        $total = (int) (clone $query)->setEagerLoads([])->reorder()->sum('amount');
        $paginator = $query->orderByDesc('spent_on')->orderByDesc('id')->paginate($perPage)->withQueryString();

        return [
            'paginator' => $paginator,
            'total' => $total,
            'counts' => [
                'semua' => Expense::query()->count(),
                'belum_ditagihkan' => $this->applyTab(Expense::query(), 'belum_ditagihkan')->count(),
                'utang' => Expense::query()->whereNull('paid_on')->count(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createExpense(array $data, User $actor): Expense
    {
        $category = ExpenseCategory::query()->findOrFail((int) $data['category_id']);
        $status = (string) $data['status'];
        $spentOn = (string) $data['spent_on'];
        $paidOn = $status === ExpenseStatus::BelumDibayar->value
            ? null
            : $this->resolvePaidOn($data['paid_on'] ?? null, $spentOn, null);

        $attributes = [
            'category_id' => $category->id,
            'client_id' => $this->nullableId($data['client_id'] ?? null),
            'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
            'amount' => (int) $data['amount'],
            'spent_on' => $spentOn,
            'item_name' => $this->nullableString($data['item_name'] ?? null),
            'supplier' => $this->nullableString($data['supplier'] ?? null),
            'notes' => $this->nullableString($data['notes'] ?? null),
            'paid_on' => $paidOn,
            'status' => $status,
        ];

        $this->assertItemNameForCategory($category, $attributes['item_name']);

        $expense = new Expense($attributes);

        /** @var Expense $created */
        $created = $this->writer->create($expense, $actor->email, 'admin');

        return $created->fresh(['category', 'client', 'schedule']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateExpense(Expense $expense, array $data, User $actor): Expense
    {
        $category = ExpenseCategory::query()->findOrFail((int) $data['category_id']);

        if (! $category->is_active && $category->id !== $expense->category_id) {
            throw ValidationException::withMessages(['category_id' => 'Kategori nonaktif tidak dapat dipilih.']);
        }

        $newAmount = (int) $data['amount'];

        $status = (string) $data['status'];
        $spentOn = (string) $data['spent_on'];
        $paidOn = $status === ExpenseStatus::BelumDibayar->value
            ? null
            : $this->resolvePaidOn($data['paid_on'] ?? null, $spentOn, $expense);

        $changes = [
            'category_id' => $category->id,
            'client_id' => $this->nullableId($data['client_id'] ?? null),
            'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
            'document_item_id' => array_key_exists('document_item_id', $data)
                ? $this->nullableId($data['document_item_id'])
                : ($expense->document_item_id !== null ? (int) $expense->document_item_id : null),
            'amount' => $newAmount,
            'spent_on' => $spentOn,
            'item_name' => $this->nullableString($data['item_name'] ?? null),
            'supplier' => $this->nullableString($data['supplier'] ?? null),
            'notes' => $this->nullableString($data['notes'] ?? null),
            'status' => $status,
            'paid_on' => $paidOn,
        ];

        $this->guard->assertLinkedFieldsMutable($expense, $changes);
        $this->assertItemNameForCategory($category, $changes['item_name']);

        /** @var Expense $updated */
        $updated = $this->writer->update(
            $expense,
            (int) $data['version'],
            $changes,
            $actor->email,
            'admin',
        );

        return $updated->fresh(['category', 'client', 'schedule']);
    }

    public function deleteExpense(Expense $expense, User $actor, ?string $reason = null): void
    {
        $documents = $this->guard->referencingDocuments(EntryType::Expense, (int) $expense->id);
        $referenced = $documents !== [];
        $cleanReason = $this->nullableString($reason);

        if ($referenced && $cleanReason === null) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan wajib diisi untuk membatalkan pengeluaran yang tertaut dokumen final.',
            ]);
        }

        DB::transaction(function () use ($expense, $actor, $referenced, $documents, $cleanReason): void {
            $before = [
                'code' => $expense->code,
                'amount' => (int) $expense->amount,
                'client_id' => $expense->client_id,
                'schedule_id' => $expense->schedule_id,
                'document_item_id' => $expense->document_item_id,
            ];

            // Soft delete: tautan schedule_id/document_item_id tetap dipertahankan.
            $expense->delete();

            $changes = [
                'reason' => $cleanReason,
                'before' => $before,
                'deleted_at' => $expense->deleted_at?->toIso8601String(),
            ];

            $this->audit->log(
                $actor->email,
                $referenced ? 'expense.cancelled' : 'expense.deleted',
                $changes,
                'expense',
                (int) $expense->id,
            );

            if ($referenced) {
                $numbers = array_values(array_filter(array_map(
                    static fn (array $document): ?string => $document['number'],
                    $documents,
                ), static fn (?string $number): bool => $number !== null && $number !== ''));

                $this->audit->log(
                    $actor->email,
                    'entry_cancelled_referenced',
                    [
                        'reason' => $cleanReason,
                        'documents' => $numbers,
                        'before' => $before,
                    ],
                    'expense',
                    (int) $expense->id,
                );
            }
        });
    }

    public function isLockedByDocument(Expense $expense): bool
    {
        if ($expense->document_item_id === null) {
            return false;
        }

        return DB::table('document_items')
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->where('document_items.id', $expense->document_item_id)
            ->where('documents.status', '<>', 'Draft')
            ->exists();
    }

    public function documentStatusFor(Expense $expense): ?string
    {
        if ($expense->document_item_id === null) {
            return null;
        }

        $status = DB::table('document_items')
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->where('document_items.id', $expense->document_item_id)
            ->value('documents.status');

        return is_string($status) ? $status : null;
    }

    /**
     * @return Collection<int, ExpenseCategory>
     */
    public function listCategories(): Collection
    {
        return ExpenseCategory::query()
            ->withCount(['expenses' => fn ($query) => $query->withTrashed()])
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createCategory(array $data, User $actor): ExpenseCategory
    {
        $name = trim((string) $data['name']);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Nama kategori wajib diisi.']);
        }

        if ($this->categoryNameExists($name)) {
            throw ValidationException::withMessages(['name' => 'Nama kategori sudah ada.']);
        }

        return DB::transaction(function () use ($name, $actor): ExpenseCategory {
            $category = ExpenseCategory::query()->create([
                'name' => $name,
                'is_active' => true,
            ]);

            $this->audit->log(
                $actor->email,
                'create',
                ['after' => ['name' => $category->name, 'is_active' => true]],
                'expense_category',
                (int) $category->id,
            );

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCategory(ExpenseCategory $category, array $data, User $actor): ExpenseCategory
    {
        $name = trim((string) $data['name']);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Nama kategori wajib diisi.']);
        }

        if ($this->categoryNameExists($name, (int) $category->id)) {
            throw ValidationException::withMessages(['name' => 'Nama kategori sudah ada.']);
        }

        $newActive = array_key_exists('is_active', $data)
            ? filter_var($data['is_active'], FILTER_VALIDATE_BOOL)
            : (bool) $category->is_active;

        return DB::transaction(function () use ($category, $name, $newActive, $actor): ExpenseCategory {
            $before = ['name' => $category->name, 'is_active' => (bool) $category->is_active];
            $category->fill(['name' => $name, 'is_active' => $newActive]);
            $category->save();
            $after = ['name' => $category->name, 'is_active' => (bool) $category->is_active];

            $changes = [];

            foreach ($after as $key => $value) {
                if ($before[$key] !== $value) {
                    $changes[$key] = ['old' => $before[$key], 'new' => $value];
                }
            }

            if ($changes !== []) {
                $this->audit->log(
                    $actor->email,
                    'update',
                    $changes,
                    'expense_category',
                    (int) $category->id,
                );
            }

            return $category;
        });
    }

    private function categoryNameExists(string $name, ?int $ignoreId = null): bool
    {
        return ExpenseCategory::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId !== null, fn (Builder $query) => $query->where('id', '<>', $ignoreId))
            ->exists();
    }

    private function applyTab(Builder $query, string $tab): Builder
    {
        if ($tab === 'utang') {
            return $query->whereNull('paid_on');
        }

        if ($tab === 'belum_ditagihkan') {
            return $query
                ->whereHas('category', fn (Builder $category) => $category->whereRaw('LOWER(name) = ?', ['sparepart']))
                ->where(function (Builder $inner): void {
                    $inner->whereNotNull('client_id')->orWhereNotNull('schedule_id');
                })
                ->whereNull('document_item_id');
        }

        return $query;
    }

    private function resolvePaidOn(mixed $paidOn, string $spentOn, ?Expense $existing): ?string
    {
        $clean = $this->nullableString($paidOn);

        if ($clean !== null) {
            return $clean;
        }

        if ($existing !== null && $existing->status === ExpenseStatus::SudahDibayar && $existing->paid_on !== null) {
            return $existing->paid_on->toDateString();
        }

        return now('Asia/Jakarta')->toDateString();
    }

    private function assertItemNameForCategory(ExpenseCategory $category, ?string $itemName): void
    {
        if (strtolower($category->name) === 'sparepart' && ($itemName === null || $itemName === '')) {
            throw ValidationException::withMessages([
                'item_name' => 'Nama barang wajib diisi untuk kategori sparepart.',
            ]);
        }
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
